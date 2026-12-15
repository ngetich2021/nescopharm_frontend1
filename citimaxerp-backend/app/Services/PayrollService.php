<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeAllowance;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;


class PayrollService
{
    public function __construct(
        private readonly KenyaPayrollCalculator $calculator,
    ) {}

    // ─── 1. Create Run ──────────────────────────────────────────────────

    public function createRun(int $month, int $year, string $companyId, string $creatorId): PayrollRun
    {
        $exists = PayrollRun::where('company_id', $companyId)
            ->where('pay_month', $month)
            ->where('pay_year', $year)
            ->exists();

        if ($exists) {
            throw new \RuntimeException(
                "A payroll run already exists for {$year}-{$month} in this company."
            );
        }

        return PayrollRun::create([
            'company_id' => $companyId,
            'pay_month'  => $month,
            'pay_year'   => $year,
            'status'     => 'draft',
            'created_by' => $creatorId,
        ]);
    }

    // ─── 2. Process Run ─────────────────────────────────────────────────

    public function processRun(PayrollRun $run): void
    {
        if ($run->is_historical) {
            throw new \RuntimeException(
                'This is a past payroll entered from the Payroll History import - its figures are as paid. Change them by importing the month again.'
            );
        }
        if ($run->status !== 'draft') {
            throw new \RuntimeException(
                "Only draft payroll runs can be processed. Current status: {$run->status}"
            );
        }

        DB::transaction(function () use ($run) {
            // Re-process scenario: wipe previous payslips
            $run->payslips()->delete();

            // Unmark any salary advances that were tied to a previous processing
            SalaryAdvance::where('deducted_in_run', $run->id)
                ->update(['deducted_in_run' => null]);

            // Get the first and last day of the pay month
            $monthStart = sprintf('%04d-%02d-01', $run->pay_year, $run->pay_month);
            $monthEnd = date('Y-m-t', strtotime($monthStart));

            // Everyone employed during the pay month, judged by their dates, not by whether they are
            // still active today (a month can be processed after someone has left):
            // 1. hired on or before its last day, and
            // 2. leaving after its first day - someone leaving during the month is paid pro rata for
            //    it, someone leaving later gets the full month. A leaving date on the 1st (or before)
            //    means they are not on that month's payroll at all.
            // Staff with no leaving date count while active; inactive without a date (e.g. suspended)
            // are left out.
            $employees = Employee::where('company_id', $run->company_id)
                ->where(function ($q) use ($monthEnd) {
                    $q->whereNull('hire_date')
                      ->orWhere('hire_date', '<=', $monthEnd);
                })
                ->where(function ($q) use ($monthStart) {
                    $q->where('termination_date', '>', $monthStart)
                      ->orWhere(fn ($q) => $q->whereNull('termination_date')->whereRaw('is_active = true'));
                })
                ->get();

            $payDate = $monthStart;

            // A month before this one is a past payroll: today's salary advances and one-time
            // allowances belong to the current payroll, so they are neither taken nor used up.
            $isPast = $run->is_historical || $monthEnd < now()->startOfMonth()->toDateString();

            foreach ($employees as $employee) {
                $this->processEmployee($run, $employee, $payDate, $monthStart, $monthEnd, $isPast);
            }
        });
    }

    private function processEmployee(PayrollRun $run, Employee $employee, string $payDate, string $monthStart, string $monthEnd, bool $isPast = false): void
    {
        // Calculate working days for proration if hired or terminated mid-month
        $workingDaysInMonth = $this->getWorkingDaysInMonth($monthStart, $monthEnd);
        $employeeWorkingDays = $this->getEmployeeWorkingDays($employee, $monthStart, $monthEnd);
        $prorationRatio = $workingDaysInMonth > 0 ? $employeeWorkingDays / $workingDaysInMonth : 1.0;

        $basicSalary = $this->toScale($employee->basic_salary);
        $basicSalary = bcmul($basicSalary, (string)$prorationRatio, 2);

        // ── Allowances ──────────────────────────────────────────────
        $allowances = $this->getApplicableAllowances($employee, $run->pay_month, $payDate);
        if ($isPast) {
            $allowances = $allowances->reject(fn ($a) => $a->frequency === 'one_time')->values();
        }

        $totalTaxableAllowances    = '0.00';
        $totalNonTaxableAllowances = '0.00';
        $allowancesSnapshot        = [];

        foreach ($allowances as $allowance) {
            $amt = $this->toScale($allowance->amount);
            $allowancesSnapshot[] = [
                'id'         => $allowance->id,
                'name'       => $allowance->name,
                'amount'     => $amt,
                'frequency'  => $allowance->frequency,
                'is_taxable' => $allowance->is_taxable,
            ];

            if ($allowance->is_taxable) {
                $totalTaxableAllowances = bcadd($totalTaxableAllowances, $amt, 2);
            } else {
                $totalNonTaxableAllowances = bcadd($totalNonTaxableAllowances, $amt, 2);
            }
        }

        $totalAllowances = bcadd($totalTaxableAllowances, $totalNonTaxableAllowances, 2);

        // ── Custom deductions ───────────────────────────────────────
        $deductions = $this->getApplicableDeductions($employee, $run->pay_month, $payDate);
        if ($isPast) {
            $deductions = $deductions->reject(fn ($d) => $d->frequency === 'one_time')->values();
        }

        $totalCustomDeductions = '0.00';
        $deductionsSnapshot    = [];

        foreach ($deductions as $deduction) {
            $amt = $this->toScale($deduction->amount);
            $deductionsSnapshot[] = [
                'id'        => $deduction->id,
                'name'      => $deduction->name,
                'amount'    => $amt,
                'frequency' => $deduction->frequency,
            ];
            $totalCustomDeductions = bcadd($totalCustomDeductions, $amt, 2);
        }

        // ── Insurance premium (from employee's statutory details) ───
        $insurancePremium = '0.00';
        $statutory = $employee->statutoryDetails;
        if ($statutory && !empty($statutory->insurance_relief_premium)) {
            $insurancePremium = $this->toScale($statutory->insurance_relief_premium);
        }

        // ── Gross pay (Kenyan law: allowances are part of gross) ────
        // Taxable allowances are added to basic salary to form gross pay
        // Non-taxable allowances (e.g. per diem) are added after tax
        $grossPay = bcadd($basicSalary, $totalTaxableAllowances, 2);

        // ── Statutory deductions via KenyaPayrollCalculator ─────────
        // Calculated on gross pay (basic + taxable allowances)
        $calc = $this->calculator->calculate($grossPay, $insurancePremium, self::statutoryOptions($employee));
        $helb = self::helbAmount($deductionsSnapshot);

        // ── Salary advances ─────────────────────────────────────────
        $advances = $isPast ? collect() : SalaryAdvance::where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)
            ->where('status', 'approved')
            ->whereNull('deducted_in_run')
            ->get();

        $salaryAdvanceDeduction = '0.00';
        foreach ($advances as $advance) {
            $salaryAdvanceDeduction = bcadd($salaryAdvanceDeduction, $this->toScale($advance->amount), 2);
        }

        // ── Totals ──────────────────────────────────────────────────
        $statutoryDeductions = bcadd(
            bcadd($calc['paye'], $calc['nssf_employee'], 2),
            bcadd($calc['shif'], $calc['housing_levy_employee'], 2),
            2
        );

        $totalDeductions = bcadd(
            bcadd($statutoryDeductions, $totalCustomDeductions, 2),
            $salaryAdvanceDeduction,
            2
        );

        // Net pay = gross + non-taxable allowances - all deductions
        $netPay = bcsub(bcadd($grossPay, $totalNonTaxableAllowances, 2), $totalDeductions, 2);
        if (bccomp($netPay, '0.00', 2) < 0) {
            $netPay = '0.00';
        }

        // ── Create payslip ──────────────────────────────────────────
        PayrollPayslip::create([
            'payroll_run_id'          => $run->id,
            'employee_id'             => $employee->id,
            'company_id'              => $run->company_id,
            'gross_pay'               => $grossPay,
            'insurance_relief_premium' => $insurancePremium,
            'allowances_json'         => $allowancesSnapshot,
            'total_allowances'        => $totalAllowances,
            'deductions_json'         => $deductionsSnapshot,
            'total_custom_deductions' => $totalCustomDeductions,
            'nssf_tier1'              => $calc['nssf_tier1'],
            'nssf_tier2'              => $calc['nssf_tier2'],
            'nssf_employee'           => $calc['nssf_employee'],
            'nssf_employer'           => $calc['nssf_employer'],
            'taxable_pay'             => $calc['taxable_pay'],
            'paye_before_relief'      => $calc['paye_before_relief'],
            'personal_relief'         => $calc['personal_relief'],
            'insurance_relief'        => $calc['insurance_relief'],
            'paye'                    => $calc['paye'],
            'shif'                    => $calc['shif'],
            'housing_levy_employee'   => $calc['housing_levy_employee'],
            'housing_levy_employer'   => $calc['housing_levy_employer'],
            'nita'                    => $calc['nita'],
            'helb'                    => $helb,
            'salary_advance_deduction' => $salaryAdvanceDeduction,
            'total_deductions'        => $totalDeductions,
            'net_pay'                 => $netPay,
        ]);

        // ── Mark salary advances as deducted ────────────────────────
        if ($advances->isNotEmpty()) {
            SalaryAdvance::whereIn('id', $advances->pluck('id'))
                ->update(['deducted_in_run' => $run->id]);
        }

        // ── Mark one-time allowances as used ────────────────────────
        foreach ($allowances as $allowance) {
            if ($allowance->frequency === 'one_time') {
                $allowance->update(['is_active' => false]);
            }
        }
    }

    // ─── 3. Approve Run ─────────────────────────────────────────────────

    public function approveRun(PayrollRun $run, string $actorId): void
    {
        if ($run->status !== 'draft') {
            throw new \RuntimeException(
                "Only draft payroll runs can be approved. Current status: {$run->status}"
            );
        }

        if ($run->payslips()->count() === 0) {
            throw new \RuntimeException(
                'Cannot approve a payroll run with no payslips. Process the run first.'
            );
        }

        $run->update([
            'status'      => 'approved',
            'approved_by' => $actorId,
            'approved_at' => now(),
        ]);
    }

    // ─── 4. Pay employees ───────────────────────────────────────────────
    // Approved -> Payment initiated (voucher prepared, no bank entry) -> Paid (payment confirmed:
    // net salaries leave the chosen bank / cash account - DR Net Salaries Payable / CR that account).

    /**
     * @param array{account_id: string, payment_method: string, payment_date: string, payment_reference?: ?string} $payment
     */
    public function initiatePayment(PayrollRun $run, string $actorId, array $payment): void
    {
        if ($run->status !== 'approved') {
            throw new \RuntimeException(
                "Only approved payroll runs can have a payment initiated. Current status: {$run->status}"
            );
        }

        $run->update([
            'status'               => 'payment_initiated',
            'payment_account_id'   => $payment['account_id'],
            'payment_method'       => $payment['payment_method'],
            'payment_date'         => $payment['payment_date'],
            'payment_reference'    => $payment['payment_reference'] ?? null,
            'payment_initiated_by' => $actorId,
            'payment_initiated_at' => now(),
        ]);
    }

    /**
     * Confirm the salaries were actually paid: posts the payment to the chosen account.
     *
     * @param array{account_id: string, payment_method: string, payment_date: string, payment_reference: string} $payment
     */
    public function markPaid(PayrollRun $run, string $actorId, array $payment): void
    {
        if (!in_array($run->status, ['approved', 'payment_initiated'], true)) {
            throw new \RuntimeException(
                $run->status === 'paid'
                    ? 'This payroll is already paid - the payment was posted once and cannot be posted again.'
                    : "Only approved payroll runs can be marked as paid. Current status: {$run->status}"
            );
        }

        $duplicate = PayrollRun::where('company_id', $run->company_id)->where('id', '!=', $run->id)
            ->where('status', 'paid')->whereRaw('LOWER(payment_reference) = ?', [mb_strtolower(trim($payment['payment_reference']))])
            ->first();
        if ($duplicate) {
            throw new \RuntimeException(sprintf(
                'Payment reference %s is already used for the %s payroll. Check the reference - the same payment cannot be recorded twice.',
                $payment['payment_reference'],
                date('F Y', mktime(0, 0, 0, $duplicate->pay_month, 1, $duplicate->pay_year)),
            ));
        }

        $run->update([
            'status'            => 'paid',
            'payment_account_id' => $payment['account_id'],
            'payment_method'    => $payment['payment_method'],
            'payment_date'      => $payment['payment_date'],
            'payment_reference' => trim($payment['payment_reference']),
            'paid_by'           => $actorId,
            'paid_at'           => \Carbon\Carbon::parse($payment['payment_date'])->setTimeFrom(now()),
        ]);
    }

    /**
     * Send an approved (or payment-initiated) run back to draft to correct it. Its payroll entry is
     * reversed by the ledger sync. A paid run, or one with statutory payments, cannot go back.
     */
    public function reopenRun(PayrollRun $run): void
    {
        if (!in_array($run->status, ['approved', 'payment_initiated'], true)) {
            throw new \RuntimeException("Only approved payroll runs that are not yet paid can be sent back to draft. Current status: {$run->status}");
        }
        if (\App\Models\StatutoryPayment::where('payroll_run_id', $run->id)->exists()) {
            throw new \RuntimeException('Statutory payments are already recorded against this payroll - delete them first.');
        }
        $run->update([
            'status' => 'draft',
            'approved_by' => null, 'approved_at' => null,
            'payment_account_id' => null, 'payment_method' => null, 'payment_date' => null, 'payment_reference' => null,
            'payment_initiated_by' => null, 'payment_initiated_at' => null,
        ]);
    }

    /** Calculator options from the employee: statutory deductions apply (Y/N) and SHIF exempt. */
    public static function statutoryOptions(Employee $employee): array
    {
        return [
            'statutory' => $employee->statutory_deductions_apply !== false,
            'shif_exempt' => (bool) $employee->shif_exempt,
        ];
    }

    /** HELB is a deduction named HELB (from the HELB deduction notice); remitted to HELB on its own. */
    public static function helbAmount(array $deductions): string
    {
        $sum = '0.00';
        foreach ($deductions as $d) {
            if (preg_match('/\bhelb\b/i', (string) ($d['name'] ?? ''))) {
                $sum = bcadd($sum, number_format((float) ($d['amount'] ?? 0), 2, '.', ''), 2);
            }
        }
        return $sum;
    }

    /**
     * A company loan repayment is a deduction named "... loan ..." (e.g. "office loan", "Company Loan
     * Deduction") that is not HELB: it pays back money the company lent, so it reduces Loans & Advances
     * (staff_advances) rather than sitting in Other Payroll Deductions Payable.
     */
    public static function loanAmount(array $deductions): string
    {
        $sum = '0.00';
        foreach ($deductions as $d) {
            $name = (string) ($d['name'] ?? '');
            if (preg_match('/\bloans?\b/i', $name) && !preg_match('/\bhelb\b/i', $name)) {
                $sum = bcadd($sum, number_format((float) ($d['amount'] ?? 0), 2, '.', ''), 2);
            }
        }
        return $sum;
    }

    // ─── 5. Generate Payslip PDF ────────────────────────────────────────

    public function generatePayslipPdf(PayrollPayslip $payslip)
    {
        $payslip->load(['employee', 'company', 'payrollRun']);

        $pdf = Pdf::loadView('payslips.payslip', ['payslip' => $payslip])
            ->setPaper('a4', 'portrait');

        $filename = sprintf(
            'payslip-%s-%04d-%02d.pdf',
            $payslip->employee->employee_number ?? $payslip->employee_id,
            $payslip->payrollRun->pay_year,
            $payslip->payrollRun->pay_month,
        );

        return $pdf->download($filename);
    }

    // ─── 6. Build P10 ──────────────────────────────────────────────────

    public function buildP10(PayrollRun $run): array
    {
        $payslips = $run->payslips()->with('employee')->get();

        $rows = [];

        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;

            $rows[] = [
                'employee_name'         => $employee->full_name,
                'kra_pin'               => $employee->kra_pin,
                'nssf_number'           => $employee->nssf_number,
                'shif_number'           => $employee->shif_number,
                'basic_salary'          => $payslip->gross_pay,
                'total_allowances'      => $payslip->total_allowances,
                'gross_pay'             => bcadd($payslip->gross_pay, $payslip->total_allowances, 2),
                'taxable_pay'           => $payslip->taxable_pay,
                'paye'                  => $payslip->paye,
                'personal_relief'       => $payslip->personal_relief,
                'insurance_relief'      => $payslip->insurance_relief,
                'nssf_employee'         => $payslip->nssf_employee,
                'nssf_employer'         => $payslip->nssf_employer,
                'shif'                  => $payslip->shif,
                'housing_levy_employee' => $payslip->housing_levy_employee,
                'housing_levy_employer' => $payslip->housing_levy_employer,
            ];
        }

        // Aggregate totals
        $totals = [
            'basic_salary'          => '0.00',
            'total_allowances'      => '0.00',
            'gross_pay'             => '0.00',
            'taxable_pay'           => '0.00',
            'paye'                  => '0.00',
            'personal_relief'       => '0.00',
            'insurance_relief'      => '0.00',
            'nssf_employee'         => '0.00',
            'nssf_employer'         => '0.00',
            'shif'                  => '0.00',
            'housing_levy_employee' => '0.00',
            'housing_levy_employer' => '0.00',
        ];

        foreach ($rows as $row) {
            foreach ($totals as $key => &$sum) {
                $sum = bcadd($sum, $row[$key] ?? '0.00', 2);
            }
            unset($sum);
        }

        return [
            'pay_month'      => $run->pay_month,
            'pay_year'       => $run->pay_year,
            'company_id'     => $run->company_id,
            'employee_count' => count($rows),
            'rows'           => $rows,
            'totals'         => $totals,
        ];
    }

    // ─── Helpers ────────────────────────────────────────────────────────

    /**
     * Retrieve EmployeeAllowance records (type = allowance) applicable for the
     * given employee and pay month, taking frequency into account.
     *
     * @return \Illuminate\Support\Collection<int, EmployeeAllowance>
     */
    private function getApplicableAllowances(Employee $employee, int $month, string $payDate): \Illuminate\Support\Collection
    {
        $allowances = EmployeeAllowance::where('employee_id', $employee->id)
            ->active()
            ->allowances()
            ->applicable($payDate)
            ->get();

        return $allowances->filter(function (EmployeeAllowance $a) use ($month) {
            return $this->frequencyApplies($a->frequency, $month, $a);
        })->values();
    }

    /**
     * Retrieve EmployeeAllowance records (type = deduction) applicable for the
     * given employee and pay month, taking frequency into account.
     *
     * @return \Illuminate\Support\Collection<int, EmployeeAllowance>
     */
    private function getApplicableDeductions(Employee $employee, int $month, string $payDate): \Illuminate\Support\Collection
    {
        $deductions = EmployeeAllowance::where('employee_id', $employee->id)
            ->active()
            ->deductions()
            ->applicable($payDate)
            ->get();

        return $deductions->filter(function (EmployeeAllowance $d) use ($month) {
            return $this->frequencyApplies($d->frequency, $month, $d);
        })->values();
    }

    /**
     * Determine whether a record with the given frequency should be applied
     * in the specified month.
     */
    private function frequencyApplies(string $frequency, int $month, EmployeeAllowance $record): bool
    {
        return match ($frequency) {
            'monthly'   => true,
            'quarterly' => $month % 3 === 0,
            'annual'    => $month === 12,
            'one_time'  => $record->is_active,
            // 'disbursed' = already paid outside payroll; tracked on the HR Allowances page only.
            default     => false,
        };
    }

    /**
     * Normalise any numeric value to a bcmath-safe string with 2 decimal places.
     */
    private function toScale(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }

    /**
     * Calculate total days in a given month (all days payable).
     */
    private function getWorkingDaysInMonth(string $monthStart, string $monthEnd): int
    {
        $start = new \DateTime($monthStart);
        $end = new \DateTime($monthEnd);
        // Days from 1st to last day of month (inclusive)
        return (int) $end->format('d');
    }

    /**
     * Calculate days employee worked (accounts for hire/termination dates, all days payable).
     * Example: Sept 15 to Sept 30 = 16 days (includes both start and end dates)
     */
    private function getEmployeeWorkingDays(Employee $employee, string $monthStart, string $monthEnd): int
    {
        $start = new \DateTime($monthStart);
        $end = new \DateTime($monthEnd);

        // Adjust start if employee was hired after month start
        if ($employee->hire_date) {
            $hireDate = new \DateTime($employee->hire_date->toDateString());
            if ($hireDate > $start) {
                $start = $hireDate;
            }
        }

        // Adjust end if employee was terminated before month end
        if ($employee->termination_date) {
            $terminationDate = new \DateTime($employee->termination_date->toDateString());
            if ($terminationDate < $end) {
                $end = $terminationDate;
            }
        }

        // Simple calculation: (end day - start day) + 1 (includes both days)
        // Example: Sept 15 to Sept 30 = (30 - 15) + 1 = 16 days
        $startDay = (int) $start->format('d');
        $endDay = (int) $end->format('d');
        return ($endDay - $startDay) + 1;
    }
}

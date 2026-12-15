<?php

namespace App\Console\Commands;

use App\Models\Employee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ApplyEmployeeTerminations extends Command
{
    protected $signature = 'employees:apply-terminations';
    protected $description = 'Mark employees inactive once their termination date has arrived, and deactivate their login';

    public function handle(): int
    {
        $ids = DB::table('employees')
            ->whereRaw('is_active = true')
            ->whereNotNull('termination_date')
            ->where('termination_date', '<=', now()->toDateString())
            ->pluck('id');

        // Written as SQL booleans: bound booleans arrive as integers, which Postgres rejects.
        $count = $ids->isEmpty() ? 0 : DB::table('employees')->whereIn('id', $ids)
            ->update(['is_active' => DB::raw('false'), 'updated_at' => now()]);
        $this->info("Employees marked inactive: {$count}");

        // Only the people who have just left lose their login, so a login switched back on later stays on.
        $logins = Employee::whereIn('id', $ids)->get()
            ->filter(fn (Employee $e) => $e->deactivateLogin() !== null)
            ->count();
        $this->info("Logins deactivated: {$logins}");

        return self::SUCCESS;
    }
}

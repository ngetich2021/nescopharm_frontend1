"use client"

import { errorText } from "@/lib/error-message"
import { displayDate } from "@/lib/date-format"
import { useEffect, useRef, useState, use } from "react"
import { useRouter } from "next/navigation"
import { Button } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Checkbox } from "@/components/ui/checkbox"
import { fetchCustomerStatement, CustomerStatement } from "@/lib/customer-statements"
import { getCustomerDisplayName } from "@/lib/customers"
import { buildBuyerBlock } from "@/lib/customer-address"
import { ArrowLeft, Download, Printer, Loader2, FileSpreadsheet } from "lucide-react"
import { useToast } from "@/hooks/use-toast"
import { documentFileName, filePeriod, printWithFileName } from "@/lib/document-names"
import { addCanvasToPdf, fixTextOffset } from "@/lib/pdf-capture"
import { exportTable, type ExportFormat } from "@/lib/table-export"
import { ExportMenu } from "@/components/export-menu"
import { useOptionalAuth } from "@/lib/auth-context"
import { ScanMeFooter } from "@/components/scan-me-footer"

function toNumber(amount: string | number | null | undefined): number {
  if (amount === null || amount === undefined) return 0
  return typeof amount === "string" ? parseFloat(amount) || 0 : amount
}

function formatAmount(amount: string | number | null | undefined): string {
  return toNumber(amount).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

function formatDate(value: string): string {
  return displayDate(new Date(value))
}

function toDateString(d: Date) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`
}

function firstOfMonthString() {
  const d = new Date()
  return toDateString(new Date(d.getFullYear(), d.getMonth(), 1))
}

function lastOfMonthString() {
  const d = new Date()
  return toDateString(new Date(d.getFullYear(), d.getMonth() + 1, 0))
}

const PERIOD_PRESETS: { label: string; range: () => [string, string] }[] = [
  { label: "This Month", range: () => [firstOfMonthString(), lastOfMonthString()] },
  {
    label: "Last Month",
    range: () => {
      const d = new Date()
      return [toDateString(new Date(d.getFullYear(), d.getMonth() - 1, 1)), toDateString(new Date(d.getFullYear(), d.getMonth(), 0))]
    },
  },
  { label: "This Year", range: () => [`${new Date().getFullYear()}-01-01`, `${new Date().getFullYear()}-12-31`] },
  { label: "Last Year", range: () => [`${new Date().getFullYear() - 1}-01-01`, `${new Date().getFullYear() - 1}-12-31`] },
]

function csvCell(value: string | number | null | undefined): string {
  const s = value === null || value === undefined ? "" : String(value)
  return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s
}

// On paper: tight rows and one line per cell, so the statement takes as few pages as possible.
const TH = "text-left px-2 py-2 print:px-1 print:py-1 font-semibold text-gray-700 border-b-2 border-gray-800 print:whitespace-nowrap print:w-auto"
const TD = "px-2 py-2 print:px-1 print:py-[2px] border-b border-gray-200 align-top print:whitespace-nowrap"
const TABLE = "w-full text-xs print:text-[9px] print:leading-tight border-collapse tabular-nums"

export default function CustomerStatementPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params)
  const router = useRouter()
  const { toast } = useToast()
  const company = useOptionalAuth()?.userProfile?.company
  const statementRef = useRef<HTMLDivElement>(null)

  const [statement, setStatement] = useState<CustomerStatement | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [isDownloading, setIsDownloading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const [dateFrom, setDateFrom] = useState(firstOfMonthString())
  const [dateTo, setDateTo] = useState(lastOfMonthString())
  // Optional sections: left off the statement (screen, print, PDF and CSV) unless ticked.
  // pendingOnly: the statement is just the bills still owed (section 1), nothing else - easy for a customer to read.
  const [include, setInclude] = useState({ pendingOnly: false, outstanding: false, orders: false, pdCheques: false })

  const loadStatement = async (from = dateFrom, to = dateTo) => {
    if (from && to && from > to) {
      toast({ title: "Invalid period", description: "The From date must be on or before the To date.", variant: "destructive" })
      return
    }
    setIsLoading(true)
    setError(null)
    try {
      const data = await fetchCustomerStatement(id, { date_from: from, date_to: to })
      setStatement(data)
    } catch (err: any) {
      setError(err.message || "Failed to load statement")
    } finally {
      setIsLoading(false)
    }
  }

  // The whole account, from the customer's first record (old-system sales included) to today.
  // The server works out the start date; the pickers then show the range it used.
  const loadAllTime = async () => {
    setIsLoading(true)
    setError(null)
    try {
      const data = await fetchCustomerStatement(id, { period: "all" })
      setStatement(data)
      setDateFrom(data.period.from)
      setDateTo(data.period.to)
    } catch (err: any) {
      setError(err.message || "Failed to load statement")
    } finally {
      setIsLoading(false)
    }
  }

  useEffect(() => {
    loadAllTime()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])

  const applyPreset = (range: [string, string]) => {
    setDateFrom(range[0])
    setDateTo(range[1])
    loadStatement(range[0], range[1])
  }

  if (isLoading && !statement) {
    return (
      <div className="flex items-center justify-center h-screen">
        <Loader2 className="h-12 w-12 animate-spin text-primary" />
      </div>
    )
  }

  if (error || !statement) {
    return (
      <div className="container mx-auto px-4 py-8">
        <div className="bg-red-50 p-6 rounded-lg">
          <h2 className="text-lg font-semibold text-red-800">Error Loading Statement</h2>
          <p className="mt-2 text-red-600">{error || "Statement not found"}</p>
          <Button variant="outline" onClick={() => router.back()} className="mt-4">
            <ArrowLeft className="h-4 w-4 mr-2" />
            Go Back
          </Button>
        </div>
      </div>
    )
  }

  const customerName = getCustomerDisplayName(statement.customer)
  const buyer = buildBuyerBlock(statement.customer)
  const transactions = statement.transactions ?? []
  const totalDebits = transactions.reduce((s, t) => s + toNumber(t.debit), 0)
  const totalCredits = transactions.reduce((s, t) => s + toNumber(t.credit), 0)
  // Only when something is due: a customer with no unpaid invoices has no ageing section at all.
  const ageing = statement.ageing?.rows.length ? statement.ageing : null
  const ageingBase = ageing ? ageing.buckets.reduce((s, b) => s + b.amount, 0) : 0
  const pendingOnly = include.pendingOnly
  const pendingBills = include.outstanding && !pendingOnly ? statement.pending_bills ?? [] : []
  const pendingTotal = pendingBills.reduce((sum, bill) => sum + toNumber(bill.pending_amount), 0)
  const pdCheques = include.pdCheques && !pendingOnly ? statement.pd_cheques ?? [] : []
  const orders = include.orders && !pendingOnly ? statement.orders ?? [] : []
  const liveOrders = orders.filter((o) => o.status !== "cancelled")
  const ordersTotal = liveOrders.reduce((s, o) => s + toNumber(o.total), 0)
  const ordersPaid = liveOrders.reduce((s, o) => s + toNumber(o.paid), 0)
  const account = statement.account
  const paymentDetails = statement.company?.payment_details
  const hasPaymentDetails = !!paymentDetails && Object.values(paymentDetails).some((v) => !!v)
  const closing = toNumber(statement.closing_balance)
  // Held cheques by maturity, against what is DUE: on each cheque's maturity date, the bills fallen due by
  // then (unpaid invoices with due date on/before it, less unallocated credit) minus the held cheques cleared
  // by then = the balance still due, so the customer can plan ahead. Bills not yet due are left out.
  // Cleared (approved) cheques are already in the balance; bounced/cancelled never reduce it.
  const dueRows = statement.ageing?.rows ?? []
  const dueUnallocated = statement.ageing ? toNumber(statement.ageing.unallocated) : closing
  const dueBy = (date: string) =>
    dueRows.filter((r) => (r.due_date || "").slice(0, 10) <= (date || "").slice(0, 10)).reduce((s, r) => s + toNumber(r.amount), 0) + dueUnallocated
  const pdRows = [...pdCheques]
    .sort((a, b) => (a.maturity_date || "").localeCompare(b.maturity_date || "") || (a.issue_date || "").localeCompare(b.issue_date || ""))
    .reduce<{ rows: { c: (typeof pdCheques)[number]; due: number | null; balance: number | null }[]; cleared: number }>(
      (acc, c) => {
        if (c.status !== "pending") return { rows: [...acc.rows, { c, due: null, balance: null }], cleared: acc.cleared }
        const cleared = acc.cleared + toNumber(c.amount)
        // Due = fallen due by maturity less the held cheques cleared by then;
        // Balance = Due + the bills not yet due (the whole account less those cheques).
        return { rows: [...acc.rows, { c, due: dueBy(c.maturity_date) - cleared, balance: closing - cleared }], cleared }
      },
      { rows: [], cleared: 0 },
    )
  // A negative balance due means the cheques cover more than has fallen due: the rest goes to later bills.
  const dueText = (v: number) => (v < -0.005 ? `Nil (${formatAmount(-v)} ahead)` : formatAmount(Math.max(0, v)))
  const pdHeldTotal = pdCheques.filter((c) => c.status === "pending").reduce((s, c) => s + toNumber(c.amount), 0)
  // Totals line: Due and Balance once every held cheque has cleared (the last held cheque's figures).
  const pdLast = [...pdRows.rows].reverse().find((r) => r.due !== null)
  const pdFinalDue = pdLast?.due ?? 0
  const pdFinalBalance = pdLast?.balance ?? closing
  const pdNote = (status: string) => (status === "approved" ? "Already credited" : "Not counted")
  const statementDate = formatDate(statement.period.to)
  const fileBase = pendingOnly
    ? documentFileName([customerName, `Pending Bills ${statementDate.replace(/\//g, "-")}`])
    : documentFileName([customerName, `Account Statement ${filePeriod(statement.period.from, statement.period.to)}`])

  const handleDownloadCSV = () => {
    const rows: (string | number | null | undefined)[][] = []
    rows.push([statement.company?.name ?? "", "STATEMENT OF ACCOUNT"])
    rows.push(["Customer", customerName])
    rows.push(["Account No.", account?.account_number ?? ""])
    rows.push(["Period", statement.period.label])
    rows.push(["Statement Date", statementDate])
    rows.push([])

    // Pending Bills Only: the ageing table, as section 1.
    if (pendingOnly) {
      rows.push([`1. PENDING BILLS (as at ${statementDate})`])
      if (!ageing) {
        rows.push(["There are no pending bills: nothing is owed."])
      } else {
        rows.push(["S/No", "Invoice No.", "Invoice Date", "Due Date", "Days Past Due", ...ageing.buckets.map((b) => b.label), "Balance (KES)"])
        ageing.rows.forEach((r, i) => {
          rows.push([i + 1, r.invoice_number, formatDate(r.invoice_date), formatDate(r.due_date), r.overdue_days, ...ageing.buckets.map((_, b) => (b === r.bucket ? r.amount.toFixed(2) : "")), r.amount.toFixed(2)])
        })
        rows.push(["", "Total", "", "", "", ...ageing.buckets.map((b) => b.amount.toFixed(2)), ageingBase.toFixed(2)])
        rows.push(["", "% of Total", "", "", "", ...ageing.buckets.map((b) => (ageingBase > 0 ? ((b.amount / ageingBase) * 100).toFixed(1) + "%" : "0.0%")), ""])
        if (ageing.unallocated !== 0) rows.push(["", "Unallocated payments / credits", "", "", "", ...ageing.buckets.map(() => ""), ageing.unallocated.toFixed(2)])
        rows.push(["", "Total Outstanding", "", "", "", ...ageing.buckets.map(() => ""), ageing.total.toFixed(2)])
      }
      rows.push([])
    }

    if (!pendingOnly) {
    rows.push(["1. TRANSACTION STATEMENT"])
    rows.push(["Date", "Cheque Received", "Reference", "Description", "Debit (KES)", "Credit (KES)", "Balance (KES)"])
    for (const t of transactions) {
      rows.push([
        formatDate(t.date),
        t.received_date ? formatDate(t.received_date) : "",
        t.reference,
        t.description,
        t.debit ? toNumber(t.debit).toFixed(2) : "",
        t.credit ? toNumber(t.credit).toFixed(2) : "",
        toNumber(t.balance).toFixed(2),
      ])
    }
    rows.push(["", "", "", "Totals", totalDebits.toFixed(2), totalCredits.toFixed(2), closing.toFixed(2)])
    rows.push(["Total Outstanding (KES)", closing.toFixed(2)])
    rows.push([])

    if (ageing) {
      rows.push([`2. ACCOUNTS RECEIVABLE AGEING ANALYSIS (as at ${formatDate(ageing.as_at)})`])
      rows.push(["S/No", "Invoice No.", "Invoice Date", "Due Date", "Days Past Due", ...ageing.buckets.map((b) => b.label), "Balance (KES)"])
      ageing.rows.forEach((r, i) => {
        rows.push([i + 1, r.invoice_number, formatDate(r.invoice_date), formatDate(r.due_date), r.overdue_days, ...ageing.buckets.map((_, b) => (b === r.bucket ? r.amount.toFixed(2) : "")), r.amount.toFixed(2)])
      })
      rows.push(["", "Total", "", "", "", ...ageing.buckets.map((b) => b.amount.toFixed(2)), ageingBase.toFixed(2)])
      rows.push(["", "% of Total", "", "", "", ...ageing.buckets.map((b) => (ageingBase > 0 ? ((b.amount / ageingBase) * 100).toFixed(1) + "%" : "0.0%")), ""])
      if (ageing.unallocated !== 0) rows.push(["", "Unallocated payments / credits", "", "", "", ...ageing.buckets.map(() => ""), ageing.unallocated.toFixed(2)])
      if (ageing.credit_notes > 0) rows.push(["", "Credit notes already taken off the above", "", "", "", ...ageing.buckets.map(() => ""), ageing.credit_notes.toFixed(2)])
      rows.push(["", "Total Outstanding", "", "", "", ...ageing.buckets.map(() => ""), ageing.total.toFixed(2)])
      rows.push([])
    }
    }

    if (pendingBills.length > 0) {
      rows.push([`${ageing ? 3 : 2}. OUTSTANDING INVOICES`])
      rows.push(["S/No", "Invoice Date", "Invoice No.", "Invoice Amount", "Balance Due", "Due Date", "Days Overdue"])
      pendingBills.forEach((b, i) => {
        rows.push([i + 1, formatDate(b.invoice_date), b.invoice_number, toNumber(b.opening_amount).toFixed(2), toNumber(b.pending_amount).toFixed(2), formatDate(b.due_date), b.overdue_days])
      })
      rows.push(["", "", "Total", "", pendingTotal.toFixed(2)])
      rows.push([])
    }

    if (orders.length > 0) {
      rows.push(["ORDERS IN THIS PERIOD"])
      rows.push(["S/No", "Order Date", "Order No.", "Invoice No.", "Status", "Payment", "Total (KES)", "Paid (KES)"])
      orders.forEach((o, i) => {
        rows.push([i + 1, formatDate(o.order_date), o.order_number, o.invoice_number ?? "", o.status, o.payment_status, toNumber(o.total).toFixed(2), toNumber(o.paid).toFixed(2)])
      })
      rows.push(["", "", "", "", "", "Total (excl. cancelled)", ordersTotal.toFixed(2), ordersPaid.toFixed(2)])
      rows.push([])
    }

    if (pdCheques.length > 0) {
      rows.push(["POST-DATED CHEQUES HELD"])
      rows.push(["S/No", "Received", "Cheque No.", "Bank", "Maturity", "Status", "Amount (KES)", "Due After Cheque (KES)", "Balance After Cheque (KES)"])
      pdRows.rows.forEach(({ c, due, balance }, i) => {
        rows.push([
          i + 1, formatDate(c.issue_date), c.cheque_number, c.bank_name, formatDate(c.maturity_date), c.status, toNumber(c.amount).toFixed(2),
          due === null ? pdNote(c.status) : due < 0 ? `Nil (${(-due).toFixed(2)} ahead)` : due.toFixed(2),
          balance === null ? "" : balance.toFixed(2),
        ])
      })
      if (pdHeldTotal > 0) {
        rows.push(["", "", "", "", "", "Held cheques total / once all clear", pdHeldTotal.toFixed(2), pdFinalDue < 0 ? `Nil (${(-pdFinalDue).toFixed(2)} ahead)` : pdFinalDue.toFixed(2), pdFinalBalance.toFixed(2)])
      }
      rows.push([])
    }

    if (hasPaymentDetails && paymentDetails) {
      rows.push(["PAYMENT DETAILS"])
      rows.push(["Bank Name", paymentDetails.bank_name])
      rows.push(["Account Name", paymentDetails.account_name])
      rows.push(["Account Number", paymentDetails.account_number])
      rows.push(["Branch", paymentDetails.bank_branch])
      rows.push(["M-PESA Paybill", paymentDetails.mpesa_paybill])
      rows.push(["M-PESA Account", paymentDetails.mpesa_account_number])
    }

    const csv = "﻿" + rows.map((r) => r.map(csvCell).join(",")).join("\r\n")
    const url = URL.createObjectURL(new Blob([csv], { type: "text/csv;charset=utf-8" }))
    const a = document.createElement("a")
    a.href = url
    a.download = `${fileBase}.csv`
    a.click()
    URL.revokeObjectURL(url)
  }

  const handleDownloadPDF = async () => {
    if (!statementRef.current) return
    setIsDownloading(true)
    try {
      const html2canvas = (await import("html2canvas")).default
      const { jsPDF } = await import("jspdf")

      const canvas = await html2canvas(statementRef.current, {
        scale: 2,
        useCORS: true,
        allowTaint: true,
        backgroundColor: "#ffffff",
        logging: false, onclone: fixTextOffset,
      })

      const pdf = new jsPDF({ orientation: "portrait", unit: "mm", format: "a4" })
      const margin = 8
      const pageWidth = pdf.internal.pageSize.getWidth()
      const pageHeight = pdf.internal.pageSize.getHeight()

      // Long statements span multiple A4 pages, breaking between rows, rather than being shrunk onto one.
      const pageCount = addCanvasToPdf(pdf, canvas, statementRef.current, margin)
      for (let i = 1; i <= pageCount; i++) {
        pdf.setPage(i)
        pdf.setFontSize(8)
        pdf.setTextColor(120)
        pdf.text(`Page ${i} of ${pageCount}`, pageWidth - margin, pageHeight - 3, { align: "right" })
      }

      pdf.save(`${fileBase}.pdf`)
      toast({ title: "Success", description: "Statement PDF downloaded successfully" })
    } catch (err) {
      console.error("Failed to generate PDF:", err)
      toast({ title: "Error", description: errorText(err, "Failed to generate PDF. Please try printing instead."), variant: "destructive" })
    } finally {
      setIsDownloading(false)
    }
  }

  // PDF is the statement as laid out on screen; CSV every section of it; Excel the transaction
  // statement with the customer, period and totals.
  const handleDownload = async (format: ExportFormat) => {
    if (format === "pdf") return handleDownloadPDF()
    if (format === "csv") return handleDownloadCSV()
    if (pendingOnly) {
      await exportTable("xlsx", {
        fileName: documentFileName([customerName, `Pending Bills ${statementDate.replace(/\//g, "-")}`]),
        title: "Pending Bills",
        subtitle: `As at ${statementDate}`,
        details: [
          ["Customer", customerName],
          ["Account No.", account?.account_number ?? "-"],
          ["Total outstanding", `KES ${closing.toLocaleString(undefined, { minimumFractionDigits: 2 })}`],
        ],
        headers: ["S/No", "Invoice No.", "Invoice Date", "Due Date", "Days Past Due", ...(ageing?.buckets ?? []).map((b) => b.label), "Balance (KES)"],
        moneyColumns: [...(ageing?.buckets ?? []).map((_, i) => 5 + i), 5 + (ageing?.buckets.length ?? 0)],
        rows: (ageing?.rows ?? []).map((r, i) => [
          i + 1,
          r.invoice_number,
          formatDate(r.invoice_date),
          formatDate(r.due_date),
          r.overdue_days,
          ...(ageing?.buckets ?? []).map((_, b) => (b === r.bucket ? r.amount : null)),
          r.amount,
        ]),
        footer: ageing
          ? [["", "Total", "", "", "", ...ageing.buckets.map((b) => b.amount), ageingBase],
             ["", "Total Outstanding", "", "", "", ...ageing.buckets.map(() => ""), ageing.total]]
          : [],
      }, company)
      return
    }
    await exportTable("xlsx", {
      fileName: fileBase,
      title: "Statement of Account",
      subtitle: statement.period.label,
      details: [
        ["Customer", customerName],
        ["Account No.", account?.account_number ?? "-"],
        ["Statement date", statementDate],
        ["Total outstanding", `KES ${closing.toLocaleString(undefined, { minimumFractionDigits: 2 })}`],
      ],
      headers: ["S/No", "Date", "Cheque Received", "Reference", "Description", "Debit", "Credit", "Balance"],
      moneyColumns: [5, 6, 7],
      rows: transactions.map((t, i) => [
        i + 1,
        formatDate(t.date),
        t.received_date ? formatDate(t.received_date) : "",
        t.reference,
        t.description,
        t.debit ? toNumber(t.debit) : null,
        t.credit ? toNumber(t.credit) : null,
        toNumber(t.balance),
      ]),
      footer: [["", "", "", "", "Totals", totalDebits, totalCredits, closing]],
    }, company)
  }

  return (
    <div className="min-h-screen bg-gray-50 print:min-h-0 print:bg-white">
      {/* Narrower page margins than the app default, for fewer printed pages. */}
      <style>{"@media print { @page { size: A4; margin: 8mm; } }"}</style>
      {/* Action Bar - hidden on print */}
      <div className="bg-white border-b print:hidden sticky top-0 z-10">
        <div className="container mx-auto px-4 py-4">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <Button variant="ghost" onClick={() => router.back()} size="sm">
              <ArrowLeft className="h-4 w-4 mr-2" />
              Back
            </Button>

            <div className="flex flex-wrap items-end gap-3">
              <div className="grid gap-1">
                <Label htmlFor="date_from" className="text-xs">From</Label>
                <Input id="date_from" type="date" className="h-8 w-[150px]" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
              </div>
              <div className="grid gap-1">
                <Label htmlFor="date_to" className="text-xs">To</Label>
                <Input id="date_to" type="date" className="h-8 w-[150px]" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
              </div>
              <Button size="sm" onClick={() => loadStatement()} disabled={isLoading}>
                {isLoading ? <Loader2 className="h-4 w-4 mr-2 animate-spin" /> : null}
                View
              </Button>
              <div className="flex flex-wrap gap-1">
                <Button variant="ghost" size="sm" className="h-8 px-2 text-xs" disabled={isLoading} onClick={loadAllTime}>
                  All Time
                </Button>
                {PERIOD_PRESETS.map((p) => (
                  <Button key={p.label} variant="ghost" size="sm" className="h-8 px-2 text-xs" disabled={isLoading} onClick={() => applyPreset(p.range())}>
                    {p.label}
                  </Button>
                ))}
              </div>
            </div>

            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
              <span className="text-xs text-muted-foreground">Include:</span>
              {([
                ["pendingOnly", "Pending Bills Only"],
                ["outstanding", "Outstanding Invoices"],
                ["orders", "Orders in this Period"],
                ["pdCheques", "Post-Dated Cheques Held"],
              ] as const).map(([key, label]) => {
                // With "Pending Bills Only" ticked the statement is just those bills, so the rest is off.
                const off = key !== "pendingOnly" && pendingOnly
                return (
                  <label
                    key={key}
                    className={`flex items-center gap-1.5 ${off ? "opacity-50 cursor-not-allowed" : "cursor-pointer"} ${key === "pendingOnly" ? "font-semibold" : ""}`}
                  >
                    <Checkbox
                      checked={include[key]}
                      disabled={off}
                      onCheckedChange={(v) => setInclude((s) => ({ ...s, [key]: v === true }))}
                    />
                    {label}
                  </label>
                )
              })}
            </div>

            <div className="flex gap-2">
              <Button variant="outline" size="sm" onClick={() => printWithFileName(fileBase)}>
                <Printer className="h-4 w-4 mr-2" />
                Print
              </Button>
              <ExportMenu onExport={handleDownload} label="Download" disabled={isDownloading} />
            </div>
          </div>
        </div>
      </div>

      {/* Statement Document */}
      <div className="container mx-auto px-4 py-8 print:p-0 print:m-0 print:max-w-none">
        <Card
          ref={statementRef}
          className="max-w-4xl mx-auto bg-white p-6 md:p-10 shadow-lg print:shadow-none print:max-w-none print:m-0 print:p-0 print:border-0 text-sm print:text-[10px] print:leading-snug text-gray-900"
        >
          {statement.company?.letterhead_url ? (
            <img
              src={statement.company.letterhead_url}
              alt={`${statement.company.name} letterhead`}
              className="w-full h-auto mb-6 print:mb-2"
              crossOrigin="anonymous"
            />
          ) : (
            <p className="text-lg font-bold mb-6">{statement.company?.name}</p>
          )}

          {/* Title */}
          <div className="flex flex-wrap print:flex-nowrap items-end justify-between gap-2 border-b-2 border-gray-800 pb-3 mb-5 print:pb-1 print:mb-2">
            <div>
              <h1 className="text-2xl print:text-base font-bold tracking-wide">STATEMENT OF ACCOUNT</h1>
              <p className="text-sm print:text-[10px] text-gray-600 mt-1 print:mt-0">For the period {statement.period.label}</p>
            </div>
            <div className="text-right text-sm print:text-[10px]">
              <p><span className="text-gray-500">Statement Date:</span> <span className="font-semibold">{statementDate}</span></p>
              {account?.account_number && (
                <p><span className="text-gray-500">Account No.:</span> <span className="font-semibold">{account.account_number}</span></p>
              )}
            </div>
          </div>

          {/* Customer + Account */}
          {/* Side by side on paper too: an A4 page is narrower than the md breakpoint. */}
          <div className="grid grid-cols-1 md:grid-cols-2 print:grid-cols-2 gap-6 mb-6 print:gap-4 print:mb-2 break-inside-avoid">
            <div>
              <p className="text-xs font-semibold uppercase tracking-wider text-gray-500 mb-1">Statement To</p>
              <p className="font-semibold text-base print:text-[11px]">{buyer.name}</p>
              {buyer.careOf && <p className="text-gray-700">c/o {buyer.careOf}</p>}
              {buyer.addressLines.map((line) => (
                <p key={line} className="text-gray-700">{line}</p>
              ))}
              {statement.customer.phone && <p className="text-gray-700">Tel: {statement.customer.phone}</p>}
              {statement.customer.email && <p className="text-gray-700">{statement.customer.email}</p>}
              {buyer.kraPin && <p className="text-gray-700 font-semibold">KRA PIN: {buyer.kraPin}</p>}
            </div>
            <div>
              <p className="text-xs font-semibold uppercase tracking-wider text-gray-500 mb-1">Account Summary</p>
              <table className="w-full text-sm print:text-[10px]">
                <tbody>
                  <tr>
                    <td className="py-0.5 text-gray-600">Payment Terms</td>
                    <td className="py-0.5 text-right font-medium">
                      {account?.payment_method === "credit" && account.credit_days ? `Net ${account.credit_days} days` : "Cash"}
                    </td>
                  </tr>
                  {account?.credit_limit != null && (
                    <tr>
                      <td className="py-0.5 text-gray-600">Credit Limit</td>
                      <td className="py-0.5 text-right font-medium">KES {formatAmount(account.credit_limit)}</td>
                    </tr>
                  )}
                  {account?.available_credit != null && (
                    <tr>
                      <td className="py-0.5 text-gray-600">Available Credit</td>
                      <td className="py-0.5 text-right font-medium">KES {formatAmount(account.available_credit)}</td>
                    </tr>
                  )}
                  <tr>
                    <td className="py-0.5 text-gray-600">Opening Balance</td>
                    <td className="py-0.5 text-right font-medium">KES {formatAmount(statement.opening_balance)}</td>
                  </tr>
                  <tr>
                    <td className="py-0.5 text-gray-600">Invoiced this Period</td>
                    <td className="py-0.5 text-right font-medium">KES {formatAmount(totalDebits)}</td>
                  </tr>
                  <tr>
                    <td className="py-0.5 text-gray-600">Payments &amp; Credits</td>
                    <td className="py-0.5 text-right font-medium">KES {formatAmount(totalCredits)}</td>
                  </tr>
                  <tr className="border-t border-gray-300">
                    <td className="pt-1.5 font-semibold">Amount Due</td>
                    <td className="pt-1.5 text-right text-base print:text-[11px] font-bold">KES {formatAmount(closing)}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          {/* Pending Bills Only with nothing owed (otherwise the ageing table below is the pending bills) */}
          {pendingOnly && !ageing && (
            <section className="mb-8 print:mb-3">
              <h2 className="text-base print:text-[11px] font-bold mb-1 print:mb-0.5">1. Pending Bills</h2>
              <p className="text-sm italic text-gray-600">There are no pending bills: nothing is owed.</p>
            </section>
          )}

          {/* 1. Transaction Statement */}
          {!pendingOnly && (
          <section className="mb-8 print:mb-3">
            <h2 className="text-base print:text-[11px] font-bold mb-2 print:mb-1">1. Transaction Statement</h2>
            <div className="overflow-x-auto">
              <table className={TABLE}>
                <thead>
                  <tr>
                    <th className={`${TH} w-24`}>Date</th>
                    <th className={`${TH} w-24`}>Cheque Received</th>
                    <th className={`${TH} w-32`}>Reference</th>
                    <th className={TH}>Description</th>
                    <th className={`${TH} text-right w-28`}>Debit (KES)</th>
                    <th className={`${TH} text-right w-28`}>Credit (KES)</th>
                    <th className={`${TH} text-right w-32`}>Balance (KES)</th>
                  </tr>
                </thead>
                <tbody>
                  {transactions.map((t, i) => {
                    const isLast = i === transactions.length - 1
                    return (
                      <tr key={i} className={t.type === "opening" ? "bg-gray-50" : ""}>
                        <td className={TD}>{formatDate(t.date)}</td>
                        <td className={TD}>{t.received_date ? formatDate(t.received_date) : ""}</td>
                        <td className={TD}>{t.reference}</td>
                        <td className={TD}>{t.description}</td>
                        <td className={`${TD} text-right`}>{t.debit ? formatAmount(t.debit) : "—"}</td>
                        <td className={`${TD} text-right`}>{t.credit ? formatAmount(t.credit) : "—"}</td>
                        <td className={`${TD} text-right ${isLast ? "font-bold" : ""}`}>{formatAmount(t.balance)}</td>
                      </tr>
                    )
                  })}
                </tbody>
                <tfoot>
                  <tr className="font-semibold">
                    <td colSpan={4} className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">Period Totals</td>
                    <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(totalDebits)}</td>
                    <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(totalCredits)}</td>
                    <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(closing)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
            {transactions.length <= 1 && (
              <p className="text-xs text-gray-500 italic mt-2">No transactions recorded in this period.</p>
            )}
            {transactions.some((t) => t.received_date) && (
              <p className="text-xs print:text-[9px] text-gray-500 italic mt-2 print:mt-1">
                A cheque is credited on its maturity date (Date); Cheque Received is the day it was collected from you.
              </p>
            )}
            <p className="mt-4 print:mt-1 text-base print:text-[11px] font-bold">Total Outstanding: KES {formatAmount(closing)}</p>
          </section>
          )}

          {/* 2. Ageing */}
          {/* With "Pending Bills Only" this same table is the whole statement, as "1. Pending Bills". */}
          {ageing && (
            <section className={pendingOnly ? "mb-8 print:mb-3" : "mb-8 border-t border-gray-200 pt-6 print:mb-3 print:pt-2"}>
              <h2 className="text-base print:text-[11px] font-bold mb-1 print:mb-0.5">
                {pendingOnly ? "1. Pending Bills" : "2. Accounts Receivable Ageing Analysis"}
              </h2>
              <p className="text-xs text-gray-500 mb-2">
                As at {formatDate(ageing.as_at)}, each unpaid invoice by its age from the invoice date
                {ageing.credit_notes > 0 && `, after credit notes of KES ${formatAmount(ageing.credit_notes)}`}
              </p>
              <div className="overflow-x-auto">
                <table className={TABLE}>
                  <thead>
                    <tr>
                      <th className={TH}>S/No</th>
                      <th className={TH}>Invoice No.</th>
                      <th className={TH}>Invoice Date</th>
                      <th className={TH}>Due Date</th>
                      <th className={`${TH} text-right`}>Days Past Due</th>
                      {ageing.buckets.map((b) => (
                        <th key={b.label} className={`${TH} text-right`}>{b.label}</th>
                      ))}
                      <th className={`${TH} text-right`}>Balance (KES)</th>
                    </tr>
                  </thead>
                  <tbody>
                    {ageing.rows.map((r, i) => (
                      <tr key={r.invoice_id}>
                        <td className={TD}>{i + 1}</td>
                        <td className={TD}>{r.invoice_number}</td>
                        <td className={TD}>{formatDate(r.invoice_date)}</td>
                        <td className={TD}>{formatDate(r.due_date)}</td>
                        <td className={`${TD} text-right`}>{r.overdue_days}</td>
                        {ageing.buckets.map((b, index) => (
                          <td key={b.label} className={`${TD} text-right`}>{index === r.bucket ? formatAmount(r.amount) : ""}</td>
                        ))}
                        <td className={`${TD} text-right`}>{formatAmount(r.amount)}</td>
                      </tr>
                    ))}
                    <tr className="font-semibold">
                      <td className={TD} colSpan={5}>Total</td>
                      {ageing.buckets.map((b) => (
                        <td key={b.label} className={`${TD} text-right`}>{formatAmount(b.amount)}</td>
                      ))}
                      <td className={`${TD} text-right`}>{formatAmount(ageingBase)}</td>
                    </tr>
                    <tr>
                      <td className={`${TD} text-gray-600`} colSpan={5}>% of Total</td>
                      {ageing.buckets.map((b) => (
                        <td key={b.label} className={`${TD} text-right text-gray-600`}>
                          {ageingBase > 0 ? `${((b.amount / ageingBase) * 100).toFixed(1)}%` : "0.0%"}
                        </td>
                      ))}
                      <td className={TD}></td>
                    </tr>
                    {ageing.unallocated !== 0 && (
                      <tr>
                        <td className={`${TD} italic text-gray-600`} colSpan={5 + ageing.buckets.length}>
                          {ageing.unallocated < 0 ? "Less: unallocated payments / credits" : "Add: unallocated balance"}
                        </td>
                        <td className={`${TD} text-right`}>{formatAmount(ageing.unallocated)}</td>
                      </tr>
                    )}
                  </tbody>
                  <tfoot>
                    <tr className="font-bold">
                      <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap" colSpan={5 + ageing.buckets.length}>Total Outstanding</td>
                      <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(ageing.total)}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </section>
          )}

          {/* 3. Outstanding Invoices */}
          {pendingBills.length > 0 && (
            <section className="mb-8 border-t border-gray-200 pt-6 print:mb-3 print:pt-2">
              <h2 className="text-base print:text-[11px] font-bold mb-2 print:mb-1">{ageing ? 3 : 2}. Outstanding Invoices</h2>
              <div className="overflow-x-auto">
                <table className={TABLE}>
                  <thead>
                    <tr>
                      <th className={TH}>S/No</th>
                      <th className={`${TH} w-24`}>Invoice Date</th>
                      <th className={TH}>Invoice No.</th>
                      <th className={`${TH} text-right w-28`}>Invoice Amt</th>
                      <th className={`${TH} text-right w-28`}>Balance Due</th>
                      <th className={`${TH} w-24`}>Due Date</th>
                      <th className={`${TH} text-right w-24`}>Days Overdue</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pendingBills.map((bill, i) => (
                      <tr key={bill.invoice_id}>
                        <td className={TD}>{i + 1}</td>
                        <td className={TD}>{formatDate(bill.invoice_date)}</td>
                        <td className={TD}>{bill.invoice_number}</td>
                        <td className={`${TD} text-right`}>{formatAmount(bill.opening_amount)}</td>
                        <td className={`${TD} text-right`}>{formatAmount(bill.pending_amount)}</td>
                        <td className={TD}>{formatDate(bill.due_date)}</td>
                        <td className={`${TD} text-right ${bill.overdue_days > 0 ? "text-red-700 font-semibold" : ""}`}>
                          {bill.overdue_days > 0 ? bill.overdue_days : "—"}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                  <tfoot>
                    <tr className="font-semibold">
                      <td colSpan={4} className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">Total</td>
                      <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(pendingTotal)}</td>
                      <td colSpan={2} className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap"></td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </section>
          )}

          {/* Orders - every order dated in the period, invoiced or not, past sales included */}
          {orders.length > 0 && (
            <section className="mb-8 border-t border-gray-200 pt-6 print:mb-3 print:pt-2">
              <h2 className="text-base print:text-[11px] font-bold mb-1 print:mb-0.5">Orders in this Period</h2>
              <p className="text-xs text-gray-500 mb-2">
                {orders.length} order{orders.length === 1 ? "" : "s"}, by order date. Cancelled orders are listed but not totalled.
              </p>
              <div className="overflow-x-auto">
                <table className={TABLE}>
                  <thead>
                    <tr>
                      <th className={`${TH} w-10`}>S/No</th>
                      <th className={`${TH} w-24`}>Order Date</th>
                      <th className={TH}>Order No.</th>
                      <th className={TH}>Invoice No.</th>
                      <th className={TH}>Status</th>
                      <th className={`${TH} text-right w-28`}>Total (KES)</th>
                      <th className={`${TH} text-right w-28`}>Paid (KES)</th>
                    </tr>
                  </thead>
                  <tbody>
                    {orders.map((o, i) => (
                      <tr key={o.id} className={o.status === "cancelled" ? "text-gray-400 line-through" : ""}>
                        <td className={TD}>{i + 1}</td>
                        <td className={TD}>{formatDate(o.order_date)}</td>
                        <td className={TD}>
                          {o.order_number}
                          {o.is_historical && <span className="ml-1 text-[10px] text-gray-500 no-underline">(past sale)</span>}
                        </td>
                        <td className={TD}>{o.invoice_number ?? "—"}</td>
                        <td className={`${TD} capitalize`}>{o.status}, {o.payment_status}</td>
                        <td className={`${TD} text-right`}>{formatAmount(o.total)}</td>
                        <td className={`${TD} text-right`}>{formatAmount(o.paid)}</td>
                      </tr>
                    ))}
                  </tbody>
                  <tfoot>
                    <tr className="font-semibold">
                      <td colSpan={5} className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">Total</td>
                      <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(ordersTotal)}</td>
                      <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(ordersPaid)}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </section>
          )}

          {/* Post-dated cheques - held, not yet credited to the account */}
          {pdCheques.length > 0 && (
            <section className="mb-8 border-t border-gray-200 pt-6 print:mb-3 print:pt-2">
              <h2 className="text-base print:text-[11px] font-bold mb-1 print:mb-0.5">Post-Dated Cheques Held</h2>
              <p className="text-xs text-gray-500 mb-2">
                Credited to the account only once cleared. Due After Cheque is what has fallen due by each cheque&apos;s maturity date, less that cheque and the ones before it; Balance After Cheque is that plus the bills not yet due.
              </p>
              <div className="overflow-x-auto">
                <table className={TABLE}>
                  <thead>
                    <tr>
                      <th className={`${TH} w-10`}>S/No</th>
                      <th className={`${TH} w-24`}>Received</th>
                      <th className={TH}>Cheque No.</th>
                      <th className={TH}>Bank</th>
                      <th className={`${TH} w-24`}>Maturity</th>
                      <th className={`${TH} w-24`}>Status</th>
                      <th className={`${TH} text-right w-28`}>Amount (KES)</th>
                      <th className={`${TH} text-right w-32`}>Due After Cheque (KES)</th>
                      <th className={`${TH} text-right w-36`}>Balance After Cheque (KES)</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pdRows.rows.map(({ c, due, balance }, i) => (
                      <tr key={c.id}>
                        <td className={TD}>{i + 1}</td>
                        <td className={TD}>{formatDate(c.issue_date)}</td>
                        <td className={TD}>{c.cheque_number}</td>
                        <td className={TD}>{c.bank_name}</td>
                        <td className={TD}>{formatDate(c.maturity_date)}</td>
                        <td className={`${TD} capitalize`}>{c.status.replace(/_/g, " ")}</td>
                        <td className={`${TD} text-right`}>{formatAmount(c.amount)}</td>
                        {due === null ? (
                          <td colSpan={2} className={`${TD} text-right text-gray-400 italic`}>{pdNote(c.status)}</td>
                        ) : (
                          <>
                            <td className={`${TD} text-right font-semibold`}>{dueText(due)}</td>
                            <td className={`${TD} text-right font-semibold`}>{formatAmount(balance ?? 0)}</td>
                          </>
                        )}
                      </tr>
                    ))}
                  </tbody>
                  {pdHeldTotal > 0 && (
                    <tfoot>
                      <tr className="font-semibold">
                        <td colSpan={6} className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">Held cheques total / once all clear</td>
                        <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">{formatAmount(pdHeldTotal)}</td>
                        <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">
                          <span className="block text-[10px] font-normal text-gray-500 print:hidden">Due</span>
                          {dueText(pdFinalDue)}
                        </td>
                        <td className="px-2 py-2 print:px-1 print:py-1 border-t-2 border-gray-800 print:whitespace-nowrap text-right">
                          <span className="block text-[10px] font-normal text-gray-500 print:hidden">Balance</span>
                          {formatAmount(pdFinalBalance)}
                        </td>
                      </tr>
                    </tfoot>
                  )}
                </table>
              </div>
            </section>
          )}

          {/* Payment Details + Remittance */}
          <section className="border-t-2 border-gray-800 pt-5 print:pt-2 grid grid-cols-1 md:grid-cols-2 print:grid-cols-2 gap-6 print:gap-4 break-inside-avoid print:text-[9px]">
            {hasPaymentDetails && paymentDetails ? (
              <div>
                <p className="text-xs font-semibold uppercase tracking-wider text-gray-500 mb-2">Payment Details</p>
                <div className="space-y-0.5 text-xs">
                  {paymentDetails.bank_name && <p><span className="font-semibold">Bank:</span> {paymentDetails.bank_name}</p>}
                  {paymentDetails.account_name && <p><span className="font-semibold">Account Name:</span> {paymentDetails.account_name}</p>}
                  {paymentDetails.account_number && <p><span className="font-semibold">Account No.:</span> {paymentDetails.account_number}</p>}
                  {paymentDetails.bank_branch && <p><span className="font-semibold">Branch:</span> {paymentDetails.bank_branch}</p>}
                  {paymentDetails.mpesa_paybill && (
                    <p className="pt-1">
                      <span className="font-semibold">M-PESA Paybill:</span> {paymentDetails.mpesa_paybill}
                      {paymentDetails.mpesa_account_number && <> &nbsp;<span className="font-semibold">Account:</span> {paymentDetails.mpesa_account_number}</>}
                    </p>
                  )}
                </div>
              </div>
            ) : <div />}
            <div className="text-xs text-gray-600 space-y-1">
              <p>Please quote your account number{account?.account_number ? ` (${account.account_number})` : ""} and invoice numbers with every payment.</p>
              <p>Kindly report any discrepancies within 14 days of the statement date, otherwise the balance shown will be deemed correct.</p>
              <p className="pt-2 text-gray-400">This is a computer-generated statement and does not require a signature.</p>
            </div>
          </section>
          <ScanMeFooter className="mt-4" />
        </Card>
      </div>
    </div>
  )
}

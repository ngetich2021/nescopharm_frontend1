"use client"

import Link from "next/link"
import { displayDate, displayDateTime } from "@/lib/date-format"
import { Fragment, useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react"
import { ExportMenu, useTableExport } from "@/components/export-menu"
import type { ExportCell } from "@/lib/table-export"
import { Card, CardContent } from "@/components/ui/card"
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs"
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Badge } from "@/components/ui/badge"
import { Switch } from "@/components/ui/switch"
import { Checkbox } from "@/components/ui/checkbox"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from "@/components/ui/command"
import { PermissionGuard } from "@/components/PermissionGuard"
import { useToast } from "@/hooks/use-toast"
import { getInventoryReport } from "@/lib/reports"
import { getProductCategories, type ProductCategory } from "@/lib/product-categories"
import { getStores, type Store } from "@/lib/stores"
import { cn } from "@/lib/utils"
import { LineSalesDialog, type LineSalesTarget } from "./line-sales-dialog"
import { getInvoiceStatusLabel } from "@/lib/invoice-status"
import {
  AlertTriangle,
  ArrowDownLeft,
  ArrowUpRight,
  Boxes,
  CalendarClock,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  Download,
  History,
  X,
  Check,
  ChevronsUpDown,
  Layers,
  Loader2,
  PackageX,
  RefreshCw,
  Search,
  TrendingUp,
  Wallet,
  ArrowDown as SortDown,
  ArrowUp as SortUp,
  ArrowUpDown as SortBoth,
} from "lucide-react"
import { documentFileName, filePeriod, todayFileDate, sessionCompanyName } from "@/lib/document-names"

type ReportType = "balance" | "low_stock" | "movement" | "stock_management"
type Row = Record<string, any>
type LineFilter = { product_id: string; variant_id?: string; name: string }

interface Column {
  key: string
  header: string
  align?: "right" | "center"
  className?: string
  render?: (row: Row) => ReactNode
  exportValue?: (row: Row) => string | number | null
  total?: (rows: Row[]) => ReactNode
}

const PAGE_SIZES = ["10", "20", "50", "100", "all"]
const EXPIRY_WARN_DAYS = 90

const qty = (n: unknown) => (n === null || n === undefined || n === "" ? "-" : Number(n).toLocaleString())
const money = (n: unknown) =>
  n === null || n === undefined ? "-" : Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
// Markup % = profit / cost x 100; Profitability % (margin) = profit / sales value (excl. VAT) x 100; "-" without a base.
const pctText = (p: unknown) => (p === null || p === undefined || p === "" ? "-" : `${Number(p).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}%`)
const pctOf = (profit: number, base: number) => (base > 0 ? Math.round((profit / base) * 10000) / 100 : null)
// Credit-note rows (Less credit notes / Net) put their figure under the matching column.
type CreditRow = { label: string; value: string; cost: string; profit: string; margin: string; markup: string; bold?: boolean }
const creditCell = (fr: CreditRow, key: string) =>
  key === "sales_revenue" ? fr.value : key === "cost_of_sales" ? fr.cost : key === "gross_profit" ? fr.profit : key === "margin_pct" ? fr.margin : key === "markup_pct" ? fr.markup : ""
const isLine = (r: Row) => r.row_type !== "parent"
const sumOf = (rows: Row[], key: string) => rows.filter(isLine).reduce((s, r) => s + Number(r[key] || 0), 0)

const daysUntil = (date?: string | null) => (date ? Math.ceil((new Date(date).getTime() - Date.now()) / 86_400_000) : null)

function ExpiryCell({ date }: { date?: string | null }) {
  const days = daysUntil(date)
  if (!date || days === null) return <span className="text-gray-400">-</span>
  const label = displayDate(new Date(date))
  if (days < 0) return <span className="font-medium text-red-600">{label} (expired)</span>
  if (days <= EXPIRY_WARN_DAYS) return <span className="font-medium text-amber-600">{label} ({days}d)</span>
  return <span>{label}</span>
}

function StatusBadge({ status }: { status?: string | null }) {
  if (!status) return null
  const styles: Record<string, string> = {
    in_stock: "bg-emerald-50 text-emerald-700 border-emerald-200",
    low_stock: "bg-amber-50 text-amber-700 border-amber-200",
    out_of_stock: "bg-red-50 text-red-700 border-red-200",
  }
  const labels: Record<string, string> = { in_stock: "In stock", low_stock: "Low", out_of_stock: "Out of stock" }
  return (
    <Badge variant="outline" className={cn("whitespace-nowrap font-medium", styles[status])}>
      {labels[status] ?? status}
    </Badge>
  )
}

function SummaryCard({ label, value, hint, icon, tone = "default" }: { label: string; value: ReactNode; hint?: string; icon: ReactNode; tone?: "default" | "red" | "amber" | "green" }) {
  const tones = {
    default: "bg-slate-100 text-slate-600",
    red: "bg-red-100 text-red-600",
    amber: "bg-amber-100 text-amber-600",
    green: "bg-emerald-100 text-emerald-600",
  }
  return (
    <Card>
      <CardContent className="flex items-start justify-between gap-3 p-5">
        <div className="min-w-0">
          <p className="text-sm text-muted-foreground">{label}</p>
          <p className="mt-1 truncate text-2xl font-semibold tabular-nums text-gray-900">{value}</p>
          {hint && <p className="mt-1 text-xs text-muted-foreground">{hint}</p>}
        </div>
        <div className={cn("rounded-lg p-2", tones[tone])}>{icon}</div>
      </CardContent>
    </Card>
  )
}

// Stock Movement: where the stock went or came from, as a chain read left to right.
type FlowStep = { label: string; value?: string | null; link?: string | null; muted?: boolean }
function flowSteps(r: Row): FlowStep[] {
  const stock: FlowStep = { label: "Stock", value: r.batch_number ? `batch ${r.batch_number}` : null, muted: true }
  const doc: FlowStep | null = r.reference_type || r.reference_number ? { label: r.reference_type ?? "", value: r.reference_number, link: r.reference_link } : null
  const party: FlowStep | null = r.party ? { label: "", value: r.party, link: r.party_link } : null
  const chain = r.direction === "out" ? [stock, doc, party] : [party, doc, stock]
  return chain.filter((s): s is FlowStep => s !== null)
}
// The expanded part of a Stock Movement row: the flow, then the invoice's details.
function FlowDetails({ row }: { row: Row }) {
  const d = row.reference_details as Row | null
  const money = (n: unknown) => Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  const facts: [string, ReactNode][] = d
    ? [
        ["Invoice date", d.invoice_date ? displayDate(new Date(d.invoice_date)) : "-"],
        ["Due date", d.due_date ? displayDate(new Date(d.due_date)) : "-"],
        ["Amount", `Ksh ${money(d.amount)}`],
        ["Balance", `Ksh ${money(d.balance)}`],
        ["Status", d.status ? getInvoiceStatusLabel(String(d.status)) : "-"], // as the Invoices list says it (draft = Pending)
        ["Order", d.order_number ?? "-"],
      ]
    : []
  return (
    <div className="space-y-3 py-1">
      <FlowCell row={row} />
      {facts.length > 0 && (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-3 lg:grid-cols-6">
          {facts.map(([k, v]) => (
            <div key={k}>
              <dt className="text-xs text-muted-foreground">{k}</dt>
              <dd className="font-medium text-gray-900">{v}</dd>
            </div>
          ))}
        </dl>
      )}
      {row.notes && <p className="text-xs text-muted-foreground">{row.notes}</p>}
    </div>
  )
}

function FlowCell({ row }: { row: Row }) {
  const steps = flowSteps(row)
  return (
    <div className="flex flex-wrap items-center gap-x-1.5 gap-y-1 leading-tight">
      {steps.map((s, i) => (
        <Fragment key={i}>
          {i > 0 && <ChevronRight className="h-3.5 w-3.5 shrink-0 text-gray-400" />}
          <span className={cn("rounded-md px-2 py-1", s.muted ? "bg-slate-100 text-gray-600" : "bg-primary/5")}>
            {s.label && <span className="mr-1 text-xs text-muted-foreground">{s.label}</span>}
            {s.link && s.value ? (
              <Link href={s.link} className="font-medium text-primary hover:underline">{s.value}</Link>
            ) : (
              s.value && <span className="font-medium text-gray-800">{s.value}</span>
            )}
          </span>
        </Fragment>
      ))}
    </div>
  )
}

// Sized items come back as a parent row followed by its sizes; keep them together
// so search, pagination and collapsing treat an item and its sizes as one block.
function groupRows(rows: Row[]): Row[][] {
  const groups: Row[][] = []
  for (const row of rows) {
    if (row.row_type === "size" && groups.length && groups[groups.length - 1][0].row_type === "parent") {
      groups[groups.length - 1].push(row)
    } else {
      groups.push([row])
    }
  }
  return groups
}

export default function InventoryReportPage() {
  const [reportType, setReportType] = useState<ReportType>("balance")
  // Stock Movement narrowed to one stock line (an item, or one size): set by the History shortcuts.
  const [lineFilter, setLineFilter] = useState<LineFilter | null>(null)
  const [direction, setDirection] = useState<"all" | "in" | "out">("all")
  // "Where it went": the sales behind a Sold figure.
  const [salesTarget, setSalesTarget] = useState<LineSalesTarget | null>(null)
  const [data, setData] = useState<Row[]>([])
  const [summary, setSummary] = useState<Row | null>(null)
  const [period, setPeriod] = useState<Row | null>(null)
  const [loading, setLoading] = useState(true)
  const [categories, setCategories] = useState<ProductCategory[]>([])
  const [stores, setStores] = useState<Store[]>([])

  const [categoryId, setCategoryId] = useState("all")
  const [storeId, setStoreId] = useState("all")
  // Stock Management: one price list's sales (NSPH, NSPD... or "none" for lines sold without a code).
  // Pricing: "all", or the ticked lists joined, e.g. "NSPH,NSPO" ("none" = lines without a price code).
  const [priceList, setPriceList] = useState("all")
  const [pricingOpen, setPricingOpen] = useState(false)
  const pickedLists = priceList === "all" ? [] : priceList.split(",")
  const togglePriceList = (code: string) => {
    const next = pickedLists.includes(code) ? pickedLists.filter((c) => c !== code) : [...pickedLists, code]
    setPriceList(next.length ? next.sort().join(",") : "all")
  }
  const [priceLists, setPriceLists] = useState<string[]>([])
  const [status, setStatus] = useState("all")
  const todayStr = () => new Date().toISOString().slice(0, 10)
  const [dateFrom, setDateFrom] = useState(todayStr)
  const [dateTo, setDateTo] = useState(todayStr)
  useEffect(() => {
    // ?tab=movement&product_id=..&variant_id=..&name=..&from=yyyy-mm-dd&to=yyyy-mm-dd opens one item's history.
    const q = new URLSearchParams(window.location.search)
    const tab = q.get("tab")
    if (tab === "balance" || tab === "low_stock" || tab === "movement" || tab === "stock_management") setReportType(tab)
    const productId = q.get("product_id")
    if (productId) setLineFilter({ product_id: productId, variant_id: q.get("variant_id") || undefined, name: q.get("name") || "this item" })
    const from = q.get("from"), to = q.get("to")
    if (from) setDateFrom(from)
    if (to) setDateTo(to)
  }, [])
  const [search, setSearch] = useState("")
  // Ticked items (the box beside S/No, or the Items picker): the cards, the Total row and the
  // export add up only these. The table still lists everything unless "Show ticked only" is on.
  const [pickedItems, setPickedItems] = useState<Set<string>>(new Set())
  const [tickedOnly, setTickedOnly] = useState(false)
  const [itemPickerOpen, setItemPickerOpen] = useState(false)
  // Click a heading to sort by it (again to reverse); sizes stay under their item.
  const [sort, setSort] = useState<{ key: string; dir: "asc" | "desc" } | null>(null)
  const [reorderOnly, setReorderOnly] = useState(false)
  // Credit notes and the Net line show only when switched on; every visit starts with them hidden.
  const [showCredit, setShowCredit] = useState(false)
  const [collapsed, setCollapsed] = useState<Set<string>>(new Set())
  // Stock Movement rows opened with the arrow (flow + invoice details).
  const [expanded, setExpanded] = useState<Set<string>>(new Set())
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState("20")

  const { toast } = useToast()
  const usesDates = reportType === "movement" || reportType === "stock_management"

  useEffect(() => {
    Promise.all([getProductCategories({ is_active: true }), getStores()])
      .then(([cats, strs]) => {
        setCategories(cats)
        setStores(strs)
      })
      .catch((error) => console.error("Error fetching filters:", error))
  }, [])

  // A slower earlier request (e.g. the previous tab) must not overwrite the latest one.
  const latestRequest = useRef(0)

  const fetchReport = useCallback(async () => {
    const requestId = ++latestRequest.current
    setLoading(true)
    try {
      const params: Record<string, string> = { type: reportType }
      if (categoryId !== "all") params.category_id = categoryId
      if (storeId !== "all") params.store_id = storeId
      if (reportType === "stock_management" && priceList !== "all") params.price_list = priceList
      if (status !== "all") params.status = status
      if (usesDates && dateFrom) params.date_from = dateFrom
      if (usesDates && dateTo) params.date_to = dateTo
      if (reportType === "movement" && lineFilter) {
        params.product_id = lineFilter.product_id
        if (lineFilter.variant_id) params.variant_id = lineFilter.variant_id
      }
      if (reportType === "movement" && direction !== "all") params.direction = direction

      const resp = await getInventoryReport(params as any)
      if (requestId !== latestRequest.current) return
      setData(Array.isArray(resp?.data) ? resp.data : [])
      setSummary(resp?.summary ?? null)
      setPeriod(resp?.period ?? null)
      if (Array.isArray((resp as any)?.price_lists)) setPriceLists((resp as any).price_lists)
    } catch (error: any) {
      if (requestId !== latestRequest.current) return
      setData([])
      setSummary(null)
      toast({ title: "Error", description: error.message || "Failed to fetch inventory report", variant: "destructive" })
    } finally {
      if (requestId === latestRequest.current) setLoading(false)
    }
  }, [reportType, categoryId, storeId, priceList, status, usesDates, dateFrom, dateTo, lineFilter, direction, toast])

  useEffect(() => {
    fetchReport()
  }, [fetchReport])

  useEffect(() => setPage(1), [reportType, search, tickedOnly, pageSize, reorderOnly, categoryId, storeId, priceList, status, dateFrom, dateTo, sort, lineFilter, direction])

  // History shortcut: Stock Movement for one line - an item (all its sizes) or one size. From Stock
  // Management the period stays; from Balance / Low stock it shows this year so far.
  const showMovements = useCallback((target: LineFilter, opts: { from?: string; to?: string; direction?: "in" | "out" } = {}) => {
    setLineFilter(target)
    setDirection(opts.direction ?? "all")
    setDateFrom(opts.from ?? `${new Date().getFullYear()}-01-01`)
    setDateTo(opts.to ?? new Date().toISOString().slice(0, 10))
    setSearch("")
    setReorderOnly(false)
    setData([])
    setSummary(null)
    setReportType("movement")
  }, [])
  useEffect(() => setSort(null), [reportType])

  const allColumns = useMemo<Column[]>(() => {
    const lineOf = (r: Row): LineFilter => ({
      product_id: r.product_id,
      // a sized item's own row covers every size; an item without sizes is "none"
      variant_id: r.row_type === "parent" ? undefined : r.variant_id ?? "none",
      name: r.name,
    })
    const history: Column = {
      key: "_history",
      header: "History",
      align: "center",
      render: (r) => (
        <Button
          variant="ghost"
          size="sm"
          className="h-7 px-2 text-primary"
          title="Where this stock came from and went: receipts, invoices and customers, returns, adjustments"
          onClick={() => showMovements(lineOf(r), reportType === "stock_management" ? { from: dateFrom, to: dateTo } : {})}
        >
          <History className="h-4 w-4" />
        </Button>
      ),
    }
    const serialNo: Column = {
      key: "_sno",
      header: "S/No.",
      className: "w-12",
      align: "center",
      render: (r) => <span className="text-gray-700">{r._sno || "-"}</span>,
    }
    const description: Column = {
      key: "name",
      header: "Item Description",
      className: "min-w-[260px]",
      render: (r) =>
        r.row_type === "parent" ? (
          <button
            type="button"
            className="flex items-center gap-2 text-left font-semibold text-gray-900"
            onClick={() =>
              setCollapsed((prev) => {
                const next = new Set(prev)
                next.has(r.item_no) ? next.delete(r.item_no) : next.add(r.item_no)
                return next
              })
            }
          >
            <ChevronDown className={cn("h-4 w-4 shrink-0 text-gray-500 transition-transform", collapsed.has(r.item_no) && "-rotate-90")} />
            <span>{r.name}</span>
            <Badge variant="secondary" className="shrink-0 font-normal">{r.size_count} sizes</Badge>
          </button>
        ) : (
          <span className={cn(r.row_type === "size" ? "pl-6 text-gray-700" : "font-medium text-gray-900", r.is_active === false && "text-gray-400 line-through")}>
            {r.name}
          </span>
        ),
    }

    switch (reportType) {
      case "low_stock":
        return [
          serialNo,
          description,
          { key: "stock_quantity", header: "In Stock", align: "right", render: (r) => qty(r.stock_quantity), total: (rows) => qty(sumOf(rows, "stock_quantity")) },
          { key: "low_stock_threshold", header: "Reorder Level", align: "right", render: (r) => (isLine(r) ? qty(r.low_stock_threshold) : "") },
          {
            key: "shortfall",
            header: "Shortfall",
            align: "right",
            render: (r) => (isLine(r) ? <span className="font-medium text-red-600">{qty(Math.max(r.low_stock_threshold - r.stock_quantity, 0))}</span> : ""),
            exportValue: (r) => (isLine(r) ? Math.max(r.low_stock_threshold - r.stock_quantity, 0) : null),
          },
          { key: "nearest_expiry", header: "Nearest Expiry", render: (r) => <ExpiryCell date={r.nearest_expiry} /> },
          { key: "stock_status", header: "Status", align: "center", render: (r) => <StatusBadge status={r.stock_status} /> },
          history,
        ]
      case "movement":
        return [
          serialNo,
          {
            key: "movement_date",
            header: "Date",
            className: "whitespace-nowrap",
            render: (r) => displayDateTime(new Date(r.movement_date)),
            exportValue: (r) => displayDateTime(new Date(r.movement_date)),
          },
          description,
          { key: "type", header: "Type", render: (r) => <span className="capitalize">{String(r.type || "").replace(/_/g, " ")}</span> },
          {
            key: "in",
            header: "In",
            align: "right",
            render: (r) => (r.direction === "in" ? <span className="font-medium text-emerald-600">+{qty(r.quantity)}</span> : ""),
            exportValue: (r) => (r.direction === "in" ? r.quantity : null),
            total: (rows) => <span className="text-emerald-600">+{qty(rows.filter((r) => r.direction === "in").reduce((s, r) => s + r.quantity, 0))}</span>,
          },
          {
            key: "out",
            header: "Out",
            align: "right",
            render: (r) => (r.direction === "out" ? <span className="font-medium text-red-600">-{qty(r.quantity)}</span> : ""),
            exportValue: (r) => (r.direction === "out" ? r.quantity : null),
            total: (rows) => <span className="text-red-600">-{qty(rows.filter((r) => r.direction === "out").reduce((s, r) => s + r.quantity, 0))}</span>,
          },
          { key: "quantity_before", header: "Before", align: "right", render: (r) => qty(r.quantity_before) },
          { key: "quantity_after", header: "After", align: "right", render: (r) => qty(r.quantity_after) },
          // Just the document (Invoice NSK/0455); the arrow opens the full flow under the row:
          // Stock (batch) -> Invoice -> Customer, with the invoice's details.
          {
            key: "reference_number",
            header: "Invoice / Document",
            className: "whitespace-nowrap",
            render: (r) => {
              const open = expanded.has(r.id)
              return (
                <div className="flex items-center gap-2">
                  <div className="leading-tight">
                    {r.reference_type && r.reference_type !== "Invoice" && <div className="text-xs text-muted-foreground">{r.reference_type}</div>}
                    {r.reference_link && r.reference_number ? (
                      <Link href={r.reference_link} className="font-medium text-primary hover:underline">{r.reference_number}</Link>
                    ) : (
                      <span className="text-gray-700">{r.reference_number || (r.reference_type ? "" : "-")}</span>
                    )}
                  </div>
                  <button
                    type="button"
                    aria-expanded={open}
                    title={open ? "Hide details" : "Show the flow: stock, invoice, customer"}
                    className="rounded-md p-1 text-gray-500 hover:bg-gray-100 hover:text-gray-900"
                    onClick={() =>
                      setExpanded((prev) => {
                        const next = new Set(prev)
                        next.has(r.id) ? next.delete(r.id) : next.add(r.id)
                        return next
                      })
                    }
                  >
                    <ChevronRight className={cn("h-4 w-4 transition-transform", open && "rotate-90")} />
                  </button>
                </div>
              )
            },
            exportValue: (r) => flowSteps(r).map((s) => [s.label, s.value].filter(Boolean).join(" ")).join(" → "),
          },
        ]
      case "stock_management":
        return [
          serialNo,
          description,
          { key: "opening_stock", header: "Opening", align: "right", render: (r) => qty(r.opening_stock), total: (rows) => qty(sumOf(rows, "opening_stock")) },
          {
            key: "stock_received",
            header: "Received",
            align: "right",
            render: (r) =>
              Number(r.stock_received) ? (
                <button type="button" className="text-primary hover:underline" title="Show the goods received" onClick={() => showMovements(lineOf(r), { from: dateFrom, to: dateTo, direction: "in" })}>
                  {qty(r.stock_received)}
                </button>
              ) : qty(r.stock_received),
            total: (rows) => qty(sumOf(rows, "stock_received")),
          },
          // Credit-note returns, returns to supplier, adjustments and stock counts in the period (+ in, - out).
          {
            key: "stock_other",
            header: "Returns / Adj.",
            align: "right",
            render: (r) =>
              Number(r.stock_other) ? (
                <button
                  type="button"
                  className={cn("hover:underline", Number(r.stock_other) < 0 ? "text-red-600" : "text-emerald-600")}
                  title="Show the returns and adjustments"
                  onClick={() => showMovements(lineOf(r), { from: dateFrom, to: dateTo })}
                >
                  {Number(r.stock_other) > 0 ? "+" : ""}{qty(r.stock_other)}
                </button>
              ) : qty(r.stock_other ?? 0),
            total: (rows) => qty(sumOf(rows, "stock_other")),
          },
          {
            key: "sales_quantity",
            header: "Sold",
            align: "right",
            render: (r) =>
              Number(r.sales_quantity) ? (
                <button
                  type="button"
                  className="font-medium text-primary hover:underline"
                  title="Where it went: invoices and customers"
                  onClick={() =>
                    setSalesTarget({
                      name: r.name,
                      product_id: r.product_id,
                      variant_id: r.row_type === "parent" ? "all" : r.variant_id ?? "none",
                      date_from: period?.date_from ?? dateFrom,
                      date_to: period?.date_to ?? dateTo,
                      price_list: priceList !== "all" ? priceList : undefined,
                    })
                  }
                >
                  {qty(r.sales_quantity)}
                </button>
              ) : qty(r.sales_quantity),
            total: (rows) => qty(sumOf(rows, "sales_quantity")),
          },
          { key: "closing_stock", header: "Closing", align: "right", render: (r) => qty(r.closing_stock), total: (rows) => qty(sumOf(rows, "closing_stock")) },
          { key: "closing_stock_value", header: "Closing Value (KES)", align: "right", render: (r) => money(r.closing_stock_value), total: (rows) => money(sumOf(rows, "closing_stock_value")) },
          // Total value (selling price excl. VAT) - cost value = gross profit.
          {
            key: "sales_revenue",
            header: "Total Value excl. VAT (KES)",
            align: "right",
            render: (r) => money(r.sales_revenue),
            total: (rows) => money(rows.filter((r) => r.row_type !== "size").reduce((s, r) => s + Number(r.sales_revenue || 0), 0)),
          },
          {
            key: "cost_of_sales",
            header: "Cost Value (KES)",
            align: "right",
            render: (r) => money(r.cost_of_sales),
            total: (rows) => money(rows.filter((r) => r.row_type !== "size").reduce((s, r) => s + Number(r.cost_of_sales || 0), 0)),
          },
          {
            key: "gross_profit",
            header: "Gross Profit (TV - CV)",
            align: "right",
            render: (r) => <span className={cn(Number(r.gross_profit) < 0 && "text-red-600")}>{money(r.gross_profit)}</span>,
            total: (rows) => money(rows.filter((r) => r.row_type !== "size").reduce((s, r) => s + Number(r.gross_profit || 0), 0)),
          },
          // Markup % = gross profit / cost value; Profitability % = gross profit / total value (excl. VAT).
          ...(["markup_pct", "margin_pct"] as const).map((key): Column => ({
            key,
            header: key === "margin_pct" ? "Profitability %" : "Markup %",
            align: "right",
            render: (r) => <span className={cn(r[key] !== null && Number(r[key]) < 0 && "text-red-600")}>{pctText(r[key])}</span>,
            exportValue: (r) => (r[key] === null || r[key] === undefined ? "" : pctText(r[key])),
            total: (rows) => {
              const top = rows.filter((r) => r.row_type !== "size")
              const sum = (k: string) => top.reduce((s, r) => s + Number(r[k] || 0), 0)
              return pctText(pctOf(sum("gross_profit"), sum(key === "margin_pct" ? "sales_revenue" : "cost_of_sales")))
            },
          })),
          { key: "months_of_stock", header: "Cover", align: "right", render: (r) => (r.months_of_stock === null || r.months_of_stock === undefined ? "-" : `${r.months_of_stock} mo`) },
          {
            key: "needs_reorder",
            header: "Reorder",
            align: "center",
            render: (r) =>
              r.needs_reorder ? (
                <Badge variant="outline" className="gap-1 whitespace-nowrap border-red-200 bg-red-50 text-red-700">
                  <AlertTriangle className="h-3 w-3" /> Reorder
                </Badge>
              ) : isLine(r) ? (
                <span className="text-gray-400">OK</span>
              ) : null,
            exportValue: (r) => (r.needs_reorder ? "Reorder" : isLine(r) ? "OK" : ""),
          },
          history,
        ]
      default:
        return [
          serialNo,
          description,
          { key: "stock_quantity", header: "In Stock", align: "right", render: (r) => qty(r.stock_quantity), total: (rows) => qty(sumOf(rows, "stock_quantity")) },
          { key: "allocated", header: "Allocated", align: "right", render: (r) => qty(r.allocated), total: (rows) => qty(sumOf(rows, "allocated")) },
          { key: "available", header: "Available", align: "right", render: (r) => qty(r.available), total: (rows) => qty(sumOf(rows, "available")) },
          { key: "unit_cost", header: "Unit Cost (KES)", align: "right", render: (r) => (isLine(r) ? money(r.unit_cost) : "") },
          { key: "stock_value", header: "Stock Value (KES)", align: "right", render: (r) => money(r.stock_value), total: (rows) => money(sumOf(rows, "stock_value")) },
          { key: "batch_count", header: "Batches", align: "right", render: (r) => qty(r.batch_count) },
          { key: "nearest_expiry", header: "Nearest Expiry", render: (r) => <ExpiryCell date={r.nearest_expiry} /> },
          { key: "stock_status", header: "Status", align: "center", render: (r) => <StatusBadge status={r.stock_status} /> },
          history,
        ]
    }
  }, [reportType, collapsed, expanded, showMovements, dateFrom, dateTo, period, priceList])
  const columns = allColumns

  const visibleGroups = useMemo(() => {
    const term = search.trim().toLowerCase()
    const matches = (r: Row) =>
      !term ||
      String(r.name ?? "").toLowerCase().includes(term) ||
      String(r.item_no ?? "").toLowerCase().startsWith(term) ||
      // Stock Movement: also by invoice / document number and customer or supplier
      String(r.reference_number ?? "").toLowerCase().includes(term) ||
      String(r.party ?? "").toLowerCase().includes(term)

    return groupRows(data)
      .map((group) => {
        const [head, ...sizes] = group
        if (tickedOnly && pickedItems.size && !pickedItems.has(String(head.name ?? ""))) return null
        let keptSizes = sizes
        if (reportType === "stock_management" && reorderOnly) keptSizes = keptSizes.filter((r) => r.needs_reorder)
        if (head.row_type !== "parent") {
          const keep = matches(head) && (!(reportType === "stock_management" && reorderOnly) || head.needs_reorder)
          return keep ? group : null
        }
        if (!matches(head)) keptSizes = keptSizes.filter(matches)
        return keptSizes.length ? [head, ...keptSizes] : null
      })
      .filter((g): g is Row[] => g !== null)
      .sort((a, b) => {
        if (!sort) return 0
        const av = a[0][sort.key], bv = b[0][sort.key]
        const blank = (v: unknown) => v === null || v === undefined || v === ""
        if (blank(av) || blank(bv)) return blank(av) === blank(bv) ? 0 : blank(av) ? 1 : -1 // blanks last
        const na = Number(av), nb = Number(bv)
        const cmp = !Number.isNaN(na) && !Number.isNaN(nb) && typeof av !== "boolean"
          ? na - nb
          : String(av).localeCompare(String(bv), undefined, { numeric: true, sensitivity: "base" })
        return sort.dir === "asc" ? cmp : -cmp
      })
  }, [data, search, pickedItems, tickedOnly, reorderOnly, reportType, sort])

  // Every item in the report, by description, for the Items box.
  const itemOptions = useMemo(
    () => Array.from(new Set(groupRows(data).map((g) => String(g[0].name ?? "")).filter(Boolean))).sort((a, b) => a.localeCompare(b)),
    [data],
  )
  const togglePicked = (name: string) =>
    setPickedItems((prev) => {
      const next = new Set(prev)
      if (next.has(name)) next.delete(name)
      else next.add(name)
      return next
    })

  const visibleRows = useMemo(() => visibleGroups.flat(), [visibleGroups])
  // What the Total row, cards and export add up: the ticked items, or everything showing.
  const tickedGroups = useMemo(
    () => (pickedItems.size ? visibleGroups.filter((g) => pickedItems.has(String(g[0].name ?? ""))) : visibleGroups),
    [visibleGroups, pickedItems],
  )
  const totalRows = useMemo(() => tickedGroups.flat(), [tickedGroups])
  const visibleNames = useMemo(() => visibleGroups.map((g) => String(g[0].name ?? "")), [visibleGroups])
  const allVisibleTicked = visibleNames.length > 0 && visibleNames.every((n) => pickedItems.has(n))
  const someVisibleTicked = visibleNames.some((n) => pickedItems.has(n))
  const toggleAllVisible = () =>
    setPickedItems((prev) => {
      const next = new Set(prev)
      if (allVisibleTicked) visibleNames.forEach((n) => next.delete(n))
      else visibleNames.forEach((n) => next.add(n))
      return next
    })
  const totalGroups = visibleGroups.length
  const size = pageSize === "all" ? Math.max(totalGroups, 1) : Number(pageSize)
  const pageCount = Math.max(Math.ceil(totalGroups / size), 1)
  const currentPage = Math.min(page, pageCount)
  const pageGroups = visibleGroups.slice((currentPage - 1) * size, currentPage * size)
  const hasTotals = columns.some((c) => c.total)
  const hasGroups = data.some((r) => r.row_type === "parent")

  // Credit notes in the period (CN-0008...), deducted after the Total: the profit they gave up comes
  // off gross profit. Credited lines with no cost anywhere are left out of profit, as sales are.
  // Gross, credit notes and Net all follow the rows showing (search, category, store, reorder filter):
  // each item row carries its own credit notes, so searching one item deducts only that item's.
  const shown = useMemo(() => {
    if (reportType !== "stock_management") return null
    const top = totalRows.filter((r) => r.row_type !== "size")
    const sum = (key: string) => top.reduce((s, r) => s + Number(r[key] || 0), 0)
    const value = sum("sales_revenue"), cost = sum("cost_of_sales"), profit = sum("gross_profit")
    const cValue = sum("credited_value"), cCost = sum("credited_cost"), cUncosted = sum("credited_uncosted")
    const numbers = Array.from(new Set(top.flatMap((r) => (r.credit_notes as string[] | undefined) ?? []))).sort()
    const netCost = cost - cCost
    const netProfit = profit - (cValue - cCost)
    const netValue = value - cValue
    return {
      cValue, cCost, cUncosted, numbers, netValue, netCost, netProfit,
      margin: pctOf(profit, value), markup: pctOf(profit, cost),
      netMargin: pctOf(netProfit, netValue), netMarkup: pctOf(netProfit, netCost),
    }
  }, [reportType, totalRows])
  const creditRows: CreditRow[] = shown && showCredit
    ? [
        {
          label: shown.numbers.length
            ? `Less credit notes (${shown.numbers.join(", ")}): KES ${money(shown.cValue)} credited${shown.cUncosted > 0 ? `, ${money(shown.cUncosted)} of it without a cost` : ""}`
            : "Less credit notes (none for these items in this range)",
          value: shown.cValue ? `-${money(shown.cValue)}` : money(0),
          cost: shown.cCost ? `-${money(shown.cCost)}` : money(0),
          profit: shown.cValue ? `-${money(shown.cValue - shown.cCost)}` : money(0),
          margin: "",
          markup: "",
        },
        { label: "Net (after credit notes)", value: money(shown.netValue), cost: money(shown.netCost), profit: money(shown.netProfit), margin: pctText(shown.netMargin), markup: pctText(shown.netMarkup), bold: true },
      ]
    : []

  const exportReport = useTableExport(() => {
    const columns = allColumns.filter((c) => c.key !== "_history")
    let rowIndex = 0
    const body = totalRows.map((r) => {
      const sno = ++rowIndex
      return columns.map((c): ExportCell => {
        if (c.key === "_sno") return sno
        if (c.exportValue) return (c.exportValue(r) ?? "") as ExportCell
        if (c.key === "nearest_expiry") return r.nearest_expiry ?? ""
        if (c.key === "stock_status") return String(r.stock_status ?? "").replace(/_/g, " ")
        if (c.key === "months_of_stock") return r.months_of_stock ?? ""
        const v = r[c.key]
        return v === null || v === undefined ? "" : (v as ExportCell)
      })
    })
    const name = ({ balance: "Stock Balance", low_stock: "Low and Out of Stock", movement: "Stock Movement", stock_management: "Stock Management" } as Record<ReportType, string>)[reportType]
    const period = usesDates && (dateFrom || dateTo) ? filePeriod(dateFrom, dateTo) : `as at ${todayFileDate()}`
    return {
      fileName: documentFileName([sessionCompanyName(), `${name} Report`, period]),
      title: `${name} Report`,
      subtitle: period,
      headers: columns.map((c) => c.header),
      rows: body,
      footer: hasTotals
        ? [
            columns.map((c, i): ExportCell => {
              if (i === 1) return creditRows.length ? "Gross" : "Total"
              const t = i > 1 && c.total ? c.total(totalRows) : ""
              return typeof t === "string" || typeof t === "number" ? t : "" // coloured totals (movement) stay off
            }),
            ...creditRows.map((fr) => columns.map((c, i): ExportCell => (i === 1 ? fr.label : creditCell(fr, c.key)))),
          ]
        : undefined,
    }
  })

  // With items picked, the cards add up just those items' lines (same rows as the table).
  const cardSummary = useMemo((): Row | null => {
    if (!summary || !pickedItems.size) return summary
    const lines = totalRows.filter(isLine)
    const top = totalRows.filter((r) => r.row_type !== "size")
    if (reportType === "movement") {
      const moves = totalRows.filter((r) => r.direction)
      return {
        ...summary,
        total_movements: moves.length,
        total_in: moves.filter((r) => r.direction === "in").reduce((t, r) => t + Number(r.quantity || 0), 0),
        total_out: moves.filter((r) => r.direction === "out").reduce((t, r) => t + Number(r.quantity || 0), 0),
      }
    }
    if (reportType === "stock_management") {
      return {
        ...summary,
        total_closing_stock: sumOf(totalRows, "closing_stock"),
        total_closing_stock_value: sumOf(totalRows, "closing_stock_value"),
        total_gross_profit: top.reduce((t, r) => t + Number(r.gross_profit || 0), 0),
        reorder_alert_count: lines.filter((r) => r.needs_reorder).length,
      }
    }
    return {
      ...summary,
      total_items: lines.length,
      total_products: tickedGroups.length,
      total_stock: sumOf(totalRows, "stock_quantity"),
      total_available: sumOf(totalRows, "available"),
      total_value: sumOf(totalRows, "stock_value"),
      low_stock_count: lines.filter((r) => r.stock_status === "low_stock").length,
      out_of_stock_count: lines.filter((r) => r.stock_status === "out_of_stock").length,
    }
  }, [summary, pickedItems, totalRows, tickedGroups, reportType])

  const renderSummary = () => {
    const summary = cardSummary
    if (!summary) return null
    if (reportType === "movement") {
      return (
        <div className="grid gap-4 sm:grid-cols-3">
          <SummaryCard label="Movements" value={qty(summary.total_movements)} icon={<Layers className="h-5 w-5" />} />
          <SummaryCard label="Units In" value={qty(summary.total_in)} icon={<ArrowDownLeft className="h-5 w-5" />} tone="green" />
          <SummaryCard label="Units Out" value={qty(summary.total_out)} icon={<ArrowUpRight className="h-5 w-5" />} tone="red" />
        </div>
      )
    }
    if (reportType === "stock_management") {
      return (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <SummaryCard
            label="Closing Stock"
            value={qty(summary.total_closing_stock)}
            hint={`as at ${displayDate(period?.closing_as_at ? new Date(period.closing_as_at) : new Date())}, end of the "To" date`}
            icon={<Boxes className="h-5 w-5" />}
          />
          <SummaryCard label="Closing Value" value={`KES ${money(summary.total_closing_stock_value)}`} hint="at buying price" icon={<Wallet className="h-5 w-5" />} />
          <SummaryCard
            label="Gross Profit"
            value={`KES ${money(shown && showCredit ? shown.netProfit : summary.total_gross_profit)}`}
            hint={[
              shown ? `Markup ${pctText(showCredit ? shown.netMarkup : shown.markup)} · Profitability ${pctText(showCredit ? shown.netMargin : shown.margin)}` : null,
              showCredit && shown?.numbers.length ? "after credit notes" : null,
              period ? `${period.date_from} to ${period.date_to}` : null,
            ].filter(Boolean).join(" · ")}
            icon={<TrendingUp className="h-5 w-5" />}
            tone="green"
          />
          <button type="button" className="text-left" onClick={() => setReorderOnly((v) => !v)} disabled={!summary.reorder_alert_count}>
            <SummaryCard
              label="Reorder Alerts"
              value={qty(summary.reorder_alert_count)}
              hint={summary.reorder_alert_count ? (reorderOnly ? "Showing only these - click to show all" : "Under 3 months of cover - click to filter") : "All lines have 3+ months of cover"}
              icon={<CalendarClock className="h-5 w-5" />}
              tone="red"
            />
          </button>
        </div>
      )
    }
    return (
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <SummaryCard
          label={reportType === "low_stock" ? "Lines Needing Stock" : "Stock Lines"}
          value={qty(summary.total_items)}
          hint={`${qty(summary.total_products)} items · each size counts as a line`}
          icon={<Layers className="h-5 w-5" />}
        />
        <SummaryCard label="Units In Stock" value={qty(summary.total_stock)} hint={`${qty(summary.total_available)} available`} icon={<Boxes className="h-5 w-5" />} />
        <SummaryCard label="Stock Value" value={`KES ${money(summary.total_value)}`} hint="at cost price" icon={<Wallet className="h-5 w-5" />} tone="green" />
        <SummaryCard
          label="Low / Out of Stock"
          value={`${qty(summary.low_stock_count)} / ${qty(summary.out_of_stock_count)}`}
          hint="lines at or below reorder level"
          icon={<PackageX className="h-5 w-5" />}
          tone={summary.out_of_stock_count ? "red" : "amber"}
        />
      </div>
    )
  }

  return (
    <PermissionGuard permissions={["can_view_reports_menu", "can_view_inventory_reports", "can_manage_system", "can_manage_company"]}>
      <div className="space-y-6">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h1 className="text-2xl font-semibold text-gray-900">Inventory Reports</h1>
            <p className="text-sm text-muted-foreground">Stock levels, values and movements. Each size of a sized item is reported as its own line.</p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {reportType === "stock_management" && (
              <label className="flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm text-gray-700">
                <Switch checked={showCredit} onCheckedChange={setShowCredit} aria-label="Show credit notes and Net" />
                Credit notes &amp; Net
              </label>
            )}
            <Button variant="outline" size="sm" onClick={fetchReport} disabled={loading}>
              <RefreshCw className={cn("mr-2 h-4 w-4", loading && "animate-spin")} /> Refresh
            </Button>
            <ExportMenu onExport={exportReport} disabled={loading || visibleRows.length === 0} />
          </div>
        </div>

        <Tabs
          value={reportType}
          onValueChange={(v) => {
            setReportType(v as ReportType)
            setLineFilter(null)
            setDirection("all")
            setReorderOnly(false)
            setData([])
            setSummary(null)
          }}
        >
          <TabsList className="h-auto flex-wrap">
            <TabsTrigger value="balance">Stock Balance</TabsTrigger>
            <TabsTrigger value="low_stock">Low &amp; Out of Stock</TabsTrigger>
            <TabsTrigger value="movement">Stock Movement</TabsTrigger>
            <TabsTrigger value="stock_management">Stock Management</TabsTrigger>
          </TabsList>
        </Tabs>

        <Card>
          <CardContent className={cn("grid gap-3 p-4 sm:grid-cols-2", reportType === "stock_management" || reportType === "movement" ? "lg:grid-cols-7" : "lg:grid-cols-6")}>
            <div className="relative lg:col-span-2">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
              <Input
                placeholder={reportType === "movement" ? "Search item, invoice no. or customer" : "Search description"}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="pl-9"
              />
            </div>
            <Select value={categoryId} onValueChange={setCategoryId}>
              <SelectTrigger><SelectValue placeholder="All categories" /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All categories</SelectItem>
                {categories.map((cat) => <SelectItem key={cat.id} value={cat.id}>{cat.name}</SelectItem>)}
              </SelectContent>
            </Select>
            <Select value={storeId} onValueChange={setStoreId}>
              <SelectTrigger><SelectValue placeholder="All stores" /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All stores</SelectItem>
                {stores.map((store) => <SelectItem key={store.id} value={store.id}>{store.name}</SelectItem>)}
              </SelectContent>
            </Select>
            {reportType === "stock_management" && (
              <Popover open={pricingOpen} onOpenChange={setPricingOpen}>
                <PopoverTrigger asChild>
                  <Button variant="outline" role="combobox" aria-label="Pricing" aria-expanded={pricingOpen} className="w-full justify-between font-normal">
                    <span className="truncate">
                      {pickedLists.length ? pickedLists.map((c) => (c === "none" ? "No code" : c)).join(", ") : "All pricing"}
                    </span>
                    <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
                  </Button>
                </PopoverTrigger>
                <PopoverContent className="w-56 p-1" align="start">
                  <p className="px-2 py-1.5 text-xs text-muted-foreground">Tick one or more price lists</p>
                  <button
                    type="button"
                    className="flex w-full items-center gap-2 rounded-sm px-2 py-1.5 text-sm hover:bg-accent"
                    onClick={() => setPriceList("all")}
                  >
                    <Check className={cn("h-4 w-4", pickedLists.length ? "opacity-0" : "opacity-100")} />
                    All pricing
                  </button>
                  {[...priceLists, "none"].map((code) => (
                    <label key={code} className="flex w-full cursor-pointer items-center gap-2 rounded-sm px-2 py-1.5 text-sm hover:bg-accent">
                      <Checkbox checked={pickedLists.includes(code)} onCheckedChange={() => togglePriceList(code)} />
                      {code === "none" ? "No price code" : code}
                    </label>
                  ))}
                </PopoverContent>
              </Popover>
            )}
            {reportType === "movement" && (
              <Select value={direction} onValueChange={(v) => setDirection(v as "all" | "in" | "out")}>
                <SelectTrigger aria-label="Direction"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">In &amp; out</SelectItem>
                  <SelectItem value="out">Out only (where it went)</SelectItem>
                  <SelectItem value="in">In only (where it came from)</SelectItem>
                </SelectContent>
              </Select>
            )}
            {usesDates ? (
              <>
                <Input type="date" aria-label="From date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
                <Input type="date" aria-label="To date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
              </>
            ) : (
              <Select value={status} onValueChange={setStatus}>
                <SelectTrigger><SelectValue placeholder="All items" /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">Active &amp; inactive</SelectItem>
                  <SelectItem value="active">Active only</SelectItem>
                  <SelectItem value="inactive">Inactive only</SelectItem>
                </SelectContent>
              </Select>
            )}
            <div className="flex flex-wrap items-center gap-2 sm:col-span-2 lg:col-span-full">
              <Popover open={itemPickerOpen} onOpenChange={setItemPickerOpen}>
                <PopoverTrigger asChild>
                  <Button variant="outline" role="combobox" aria-expanded={itemPickerOpen} className="w-full justify-between font-normal sm:w-80">
                    {pickedItems.size ? `${pickedItems.size} item${pickedItems.size === 1 ? "" : "s"} ticked` : "Tick items (or use the boxes by S/No)"}
                    <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
                  </Button>
                </PopoverTrigger>
                <PopoverContent className="w-[min(24rem,calc(100vw-2rem))] p-0" align="start">
                  <Command>
                    <CommandInput placeholder="Type an item description" />
                    <CommandList>
                      <CommandEmpty>No item with that description in this report.</CommandEmpty>
                      <CommandGroup>
                        {itemOptions.map((name) => (
                          <CommandItem key={name} value={name} onSelect={() => togglePicked(name)}>
                            <Check className={cn("mr-2 h-4 w-4", pickedItems.has(name) ? "opacity-100" : "opacity-0")} />
                            {name}
                          </CommandItem>
                        ))}
                      </CommandGroup>
                    </CommandList>
                  </Command>
                </PopoverContent>
              </Popover>
              {Array.from(pickedItems).map((name) => (
                <Badge key={name} variant="secondary" className="gap-1 font-normal">
                  {name}
                  <button type="button" aria-label={`Remove ${name}`} onClick={() => togglePicked(name)}>
                    <X className="h-3 w-3" />
                  </button>
                </Badge>
              ))}
              {pickedItems.size > 0 && (
                <>
                  <label className="flex items-center gap-2 text-sm text-gray-700">
                    <Switch checked={tickedOnly} onCheckedChange={setTickedOnly} aria-label="Show ticked only" />
                    Show ticked only
                  </label>
                  <Button variant="ghost" size="sm" className="h-7" onClick={() => { setPickedItems(new Set()); setTickedOnly(false) }}>
                    Clear ticks
                  </Button>
                </>
              )}
            </div>
          </CardContent>
        </Card>

        {reportType === "movement" && lineFilter && (
          <div className="flex flex-wrap items-center gap-2 rounded-md border border-primary/30 bg-primary/5 px-4 py-2 text-sm">
            <History className="h-4 w-4 text-primary" />
            <span>
              History of <span className="font-semibold">{lineFilter.name}</span>
              {direction === "out" ? " - out only" : direction === "in" ? " - in only" : ""}
            </span>
            <Button variant="ghost" size="sm" className="ml-auto h-7" onClick={() => setLineFilter(null)}>
              <X className="mr-1 h-3.5 w-3.5" /> Show all items
            </Button>
          </div>
        )}

        {!loading && renderSummary()}

        <Card className="overflow-hidden">
          {hasGroups && !loading && (
            <div className="flex items-center justify-between border-b bg-gray-50/60 px-4 py-2 text-xs text-muted-foreground">
              <span>Each size is listed under its item. Click an item to collapse its sizes.</span>
              <div className="flex gap-3">
                <button type="button" className="hover:text-gray-900" onClick={() => setCollapsed(new Set())}>Expand all</button>
                <button type="button" className="hover:text-gray-900" onClick={() => setCollapsed(new Set(data.filter((r) => r.row_type === "parent").map((r) => r.item_no)))}>Collapse all</button>
              </div>
            </div>
          )}
          <Table scroll="max-h-[70vh]">
              <TableHeader className="sticky top-0 z-10 bg-white shadow-[0_1px_0_0_hsl(var(--border))]">
                <TableRow>
                  {columns.map((c) => (
                    <TableHead key={c.key} className={cn("whitespace-nowrap text-xs font-semibold uppercase tracking-wide text-gray-600", c.align === "right" && "text-right", c.align === "center" && "text-center", c.className)}>
                      {c.key === "_sno" ? (
                        <span className="inline-flex items-center gap-2">
                          <Checkbox
                            checked={allVisibleTicked ? true : someVisibleTicked ? "indeterminate" : false}
                            onCheckedChange={toggleAllVisible}
                            aria-label="Tick every item showing"
                          />
                          {c.header}
                        </span>
                      ) : c.key === "_history" ? c.header : (
                        <button
                          type="button"
                          title="Sort"
                          onClick={() => setSort((cur) => cur?.key === c.key
                            ? { key: c.key, dir: cur.dir === "asc" ? "desc" : "asc" }
                            // numbers start highest first, text A-Z
                            : { key: c.key, dir: ["name", "item_no", "sku", "category", "store", "reference_number", "party", "batch_number", "type", "nearest_expiry", "movement_date"].includes(c.key) ? "asc" : "desc" })}
                          className={cn("inline-flex items-center gap-1 uppercase hover:text-gray-900", c.align === "right" && "flex-row-reverse")}
                        >
                          {c.header}
                          {sort?.key !== c.key ? <SortBoth className="h-3 w-3 opacity-40" /> : sort.dir === "asc" ? <SortUp className="h-3 w-3" /> : <SortDown className="h-3 w-3" />}
                        </button>
                      )}
                    </TableHead>
                  ))}
                </TableRow>
              </TableHeader>
              <TableBody>
                {loading ? (
                  <TableRow>
                    <TableCell colSpan={columns.length} className="h-48 text-center">
                      <Loader2 className="mx-auto h-6 w-6 animate-spin text-gray-400" />
                      <p className="mt-2 text-sm text-muted-foreground">Loading report...</p>
                    </TableCell>
                  </TableRow>
                ) : pageGroups.length === 0 ? (
                  <TableRow>
                    <TableCell colSpan={columns.length} className="h-40 text-center text-muted-foreground">
                      {search || reorderOnly ? "No lines match the current filters." : "Nothing to report for this selection."}
                    </TableCell>
                  </TableRow>
                ) : (
                  (() => {
                    let rowIndex = 0
                    const baseNum = (currentPage - 1) * (pageSize === "all" ? Math.max(totalGroups, 1) : Number(pageSize))
                    return pageGroups.map((group) => (
                      <Fragment key={`${group[0].item_no}-${group[0].id ?? group[0].product_id}`}>
                        {group.map((row, i) => {
                          if (row.row_type === "size" && collapsed.has(group[0].item_no)) return null
                          const sno = baseNum + (++rowIndex)
                          return (
                            <Fragment key={row.id ?? `${row.product_id}-${row.variant_id ?? ""}-${i}`}>
                            <TableRow
                              className={cn(
                                row.row_type === "parent" && "bg-slate-50 hover:bg-slate-100",
                                row.row_type === "size" && "border-b-slate-100",
                                row.stock_status === "out_of_stock" && reportType === "balance" && "bg-red-50/40",
                                pickedItems.has(String(group[0].name ?? "")) && "bg-primary/5",
                              )}
                            >
                              {columns.map((c) => {
                                const cellRow = c.key === "_sno" ? { ...row, _sno: sno } : row
                                return (
                                  <TableCell key={c.key} className={cn("py-2.5 text-sm tabular-nums", c.align === "right" && "text-right", c.align === "center" && "text-center", c.className)}>
                                    {c.key === "_sno" && i === 0 ? (
                                      <span className="inline-flex items-center gap-2">
                                        <Checkbox
                                          checked={pickedItems.has(String(row.name ?? ""))}
                                          onCheckedChange={() => togglePicked(String(row.name ?? ""))}
                                          onClick={(e) => e.stopPropagation()}
                                          aria-label={`Tick ${row.name}`}
                                        />
                                        {c.render ? c.render(cellRow) : cellRow[c.key] ?? "-"}
                                      </span>
                                    ) : c.render ? c.render(cellRow) : cellRow[c.key] ?? "-"}
                                  </TableCell>
                                )
                              })}
                            </TableRow>
                            {reportType === "movement" && expanded.has(row.id) && (
                              <TableRow className="bg-slate-50/70 hover:bg-slate-50/70">
                                <TableCell />
                                <TableCell colSpan={columns.length - 1}>
                                  <FlowDetails row={row} />
                                </TableCell>
                              </TableRow>
                            )}
                            </Fragment>
                          )
                        })}
                      </Fragment>
                    ))
                  })()
                )}
              </TableBody>
              {hasTotals && !loading && visibleRows.length > 0 && (
                <TableFooter className="sticky bottom-0 bg-gray-100">
                  <TableRow>
                    {columns.map((c, i) => (
                      <TableCell key={c.key} className={cn("py-2.5 text-sm font-semibold tabular-nums", c.align === "right" && "text-right", c.align === "center" && "text-center")}>
                        {i <= 1
                          ? (i === 0 ? "" : `${creditRows.length ? "Gross" : "Total"}${pickedItems.size ? ` (${tickedGroups.length} ticked item${tickedGroups.length === 1 ? "" : "s"})` : ""}`)
                          : c.total ? c.total(totalRows) : ""}
                      </TableCell>
                    ))}
                  </TableRow>
                  {/* Credit notes dated in the period are deducted at the end: Less credit notes, then Net. */}
                  {creditRows.map((fr) => (
                    <TableRow key={fr.label}>
                      {/* The label spans S/No and Description and wraps there. */}
                      <TableCell colSpan={2} className={cn("py-2 text-sm", fr.bold && "font-semibold")}>
                        {fr.label}
                      </TableCell>
                      {columns.slice(2).map((c) => (
                        <TableCell key={c.key} className={cn("py-2 text-sm tabular-nums", fr.bold && "font-semibold", c.align === "right" && "text-right", c.align === "center" && "text-center")}>
                          {creditCell(fr, c.key)}
                        </TableCell>
                      ))}
                    </TableRow>
                  ))}
                </TableFooter>
              )}
            </Table>

          {!loading && totalGroups > 0 && (
            <div className="flex flex-col gap-3 border-t px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
              <div className="flex items-center gap-2 text-muted-foreground">
                <span>Rows per page</span>
                <Select value={pageSize} onValueChange={setPageSize}>
                  <SelectTrigger className="h-8 w-20"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {PAGE_SIZES.map((s) => <SelectItem key={s} value={s}>{s === "all" ? "All" : s}</SelectItem>)}
                  </SelectContent>
                </Select>
                <span>
                  {hasGroups ? "items" : "rows"} {(currentPage - 1) * size + 1}-{Math.min(currentPage * size, totalGroups)} of {totalGroups}
                  {visibleRows.length !== totalGroups && ` (${visibleRows.filter(isLine).length} stock lines)`}
                </span>
              </div>
              <div className="flex items-center gap-2">
                <Button variant="outline" size="sm" onClick={() => setPage(currentPage - 1)} disabled={currentPage <= 1}>
                  <ChevronLeft className="h-4 w-4" />
                </Button>
                <span className="text-muted-foreground">Page {currentPage} of {pageCount}</span>
                <Button variant="outline" size="sm" onClick={() => setPage(currentPage + 1)} disabled={currentPage >= pageCount}>
                  <ChevronRight className="h-4 w-4" />
                </Button>
              </div>
            </div>
          )}
        </Card>
        <LineSalesDialog
          target={salesTarget}
          onClose={() => setSalesTarget(null)}
          onShowMovements={(t) => {
            setSalesTarget(null)
            showMovements(
              { product_id: t.product_id, variant_id: t.variant_id === "all" ? undefined : t.variant_id, name: t.name },
              { from: t.date_from, to: t.date_to, direction: "out" },
            )
          }}
        />
      </div>
    </PermissionGuard>
  )
}

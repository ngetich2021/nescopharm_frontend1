import apiCall from "./api";

export interface DeliveryInvoice {
  id: string;
  company_id: string;
  order_dispatch_id: string;
  delivery_rate_id: string | null;
  invoice_number: string;
  transporter_invoice_number?: string | null;
  transporter_name: string;
  zone: string;
  number_of_cartons: number;
  rate_per_carton: string | number;
  total_amount: string | number;
  status: "pending" | "paid" | "cancelled";
  payment_method: string | null;
  payment_reference: string | null;
  payment_date: string | null;
  cheque_number?: string | null;
  bank_name?: string | null;
  cheque_maturity_date?: string | null;
  amount_paid: string | number;
  notes: string | null;
  invoice_date?: string | null;
  order_reference?: string | null;
  supplier_id?: string | null;
  // Paid from Petty Cash: the expense that paid it (the invoice then posts nothing itself).
  expense_id?: string | null;
  expense?: {
    id: string;
    expense_number: string;
    expense_date: string;
    amount: string | number;
    description?: string | null;
    vendor_name?: string | null;
    payment_method?: string | null;
    status?: string | null;
  } | null;
  created_at: string;
  updated_at: string;
  // Laravel serializes eager-loaded relations in snake_case (matching the
  // relationship method name lower-snaked), which for created_by/paid_by
  // happens to collide with - and override - the raw FK column name.
  order_dispatch?: {
    id: string;
    dispatch_number: string;
    order_id?: string;
    order?: {
      id: string;
      order_number: string;
      customer?: {
        id: string;
        name: string;
        business_name?: string | null;
        customer_type?: string | null;
        address?: string | null;
        postal_code?: string | null;
        city?: string | null;
        county?: string | null;
        country?: string | null;
        pin_number?: string | null;
      };
    };
  };
  logistic?: {
    id: string;
    driver_name?: string | null;
    driver_contact?: string | null;
    delivery_person?: { id: string; full_name: string; phone_number?: string | null } | null;
  } | null;
  created_by?: { id: string; first_name: string; last_name: string; email?: string } | string;
  paid_by?: { id: string; first_name: string; last_name: string; email?: string } | string | null;
  company?: {
    id: string;
    name: string;
    logo_url?: string | null;
    letterhead_url?: string | null;
    address?: string | null;
    phone?: string | null;
    email?: string | null;
  } | null;
}

export interface DeliveryInvoicesResponse {
  status: string;
  data: DeliveryInvoice[];
  pagination: {
    total: number;
    per_page: number;
    current_page: number;
    last_page: number;
    from: number;
    to: number;
  };
  // Every pending invoice matching the filters, not only this page's.
  pending_count?: number;
  // Everything matching the search, all pages; a cancelled invoice is not counted.
  totals?: { count: number; total: number; paid: number; unpaid: number };
}

export async function getDeliveryInvoices(params?: {
  status?: string;
  search?: string;
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
  page?: number;
  per_page?: number | 'all';
}): Promise<DeliveryInvoicesResponse> {
  const qs = new URLSearchParams();
  if (params?.status) qs.append('status', params.status);
  if (params?.search) qs.append('search', params.search);
  if (params?.sort_by) qs.append('sort_by', params.sort_by);
  if (params?.sort_order) qs.append('sort_order', params.sort_order);
  if (params?.page) qs.append('page', params.page.toString());
  if (params?.per_page) qs.append('per_page', params.per_page.toString());

  const queryString = qs.toString() ? `?${qs.toString()}` : '';
  const response = await apiCall<DeliveryInvoicesResponse>(`/delivery-invoices${queryString}`, "GET");
  return {
    status: response.status || 'success',
    data: response.data || [],
    pagination: response.pagination || { total: 0, per_page: 20, current_page: 1, last_page: 0, from: 0, to: 0 },
    pending_count: response.pending_count,
    totals: response.totals,
  };
}

export async function exportDeliveryInvoicesToExcel(params?: {
  status?: string;
  search?: string;
  supplierId?: string;
}): Promise<void> {
  const qs = new URLSearchParams();
  if (params?.status) qs.append('status', params.status);
  if (params?.search) qs.append('search', params.search);
  if (params?.supplierId) qs.append('supplier_id', params.supplierId);

  const queryString = qs.toString() ? `?${qs.toString()}` : '';
  // Downloaded here rather than opened in another window.
  const token = typeof window !== "undefined" ? localStorage.getItem("token") : null;
  const res = await fetch(`${process.env.NEXT_PUBLIC_API_URL}/delivery-invoices/export/excel${queryString}`, {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  });
  if (!res.ok) throw new Error(`Export failed (${res.status})`);
  const link = document.createElement('a');
  link.href = URL.createObjectURL(await res.blob());
  link.download = `delivery-invoices-${new Date().toISOString().slice(0, 10)}.xlsx`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(link.href), 10000);
}

/** Preview (dryRun) or save a delivery invoices sheet. Paid rows also record the transporter payment. */
export async function importDeliveryInvoices(file: File, dryRun: boolean = true): Promise<any> {
  const form = new FormData();
  form.append("file", file);
  form.append("dry_run", dryRun ? "1" : "0");
  const token = typeof window !== "undefined" ? localStorage.getItem("token") : null;
  const res = await fetch(`${process.env.NEXT_PUBLIC_API_URL}/data-import/delivery_invoices`, {
    method: "POST",
    headers: token ? { Authorization: `Bearer ${token}` } : {},
    body: form,
  });
  const body = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(typeof body.message === "string" ? body.message : "Import failed");
  return body;
}

export interface Transporter {
  supplier_id: string;
  name: string;
  invoices: number;
  billed: number;
  paid: number;
  balance: number;
}

/** Transporters with their totals; each one's statement is its supplier statement. */
export async function getTransporters(): Promise<Transporter[]> {
  const response = await apiCall<{ data: Transporter[] }>("/delivery-invoices/transporters", "GET");
  return response.data ?? [];
}

export async function getDeliveryInvoice(id: string): Promise<DeliveryInvoice> {
  const response = await apiCall<{ delivery_invoice: DeliveryInvoice }>(`/delivery-invoices/${id}`, "GET");
  return response.delivery_invoice;
}

export async function payDeliveryInvoice(
  id: string,
  data: {
    payment_method: string;
    payment_reference?: string;
    payment_date?: string;
    cheque_number?: string;
    bank_name?: string;
    cheque_maturity_date?: string;
  }
): Promise<DeliveryInvoice> {
  const response = await apiCall<{ delivery_invoice: DeliveryInvoice }>(`/delivery-invoices/${id}/pay`, "POST", data);
  return response.delivery_invoice;
}

/** An expense that may have paid a delivery invoice from Petty Cash, with how well it matches. */
export interface ExpenseMatch {
  id: string;
  expense_number: string;
  expense_date: string;
  vendor_name: string | null;
  description: string | null;
  amount: number;
  payment_method: string | null;
  account: string | null;
  linked: boolean;
  nsk_match: boolean;
  amount_match: boolean;
  score: number;
  days: number;
}

/** Expenses that may be this invoice's Petty Cash payment, best match first; search looks through all expenses. */
export async function getExpenseMatches(id: string, search?: string): Promise<{ nsk: string | null; amount: number; expenses: ExpenseMatch[] }> {
  const qs = search ? `?search=${encodeURIComponent(search)}` : "";
  const response = await apiCall<{ data: { nsk: string | null; amount: number; expenses: ExpenseMatch[] } }>(`/delivery-invoices/${id}/expense-matches${qs}`, "GET");
  return response.data ?? { nsk: null, amount: 0, expenses: [] };
}

/** Mark a delivery invoice paid from Petty Cash by an expense already recorded. Returns the server's message. */
export async function linkDeliveryInvoiceExpense(id: string, expenseId: string): Promise<string> {
  const response = await apiCall<{ message: string }>(`/delivery-invoices/${id}/link-expense`, "POST", { expense_id: expenseId });
  return response?.message || "Linked.";
}

/** Undo the Petty Cash link: the invoice is unpaid again. Returns the server's message. */
export async function unlinkDeliveryInvoiceExpense(id: string): Promise<string> {
  const response = await apiCall<{ message: string }>(`/delivery-invoices/${id}/unlink-expense`, "POST");
  return response?.message || "Unlinked.";
}

/** Delete an unpaid delivery invoice; its dispatch goes back to Dispatch Order to be entered again. Returns the server's message. */
export async function deleteDeliveryInvoice(id: string): Promise<string> {
  const response = await apiCall<{ status: string; message: string }>(`/delivery-invoices/${id}`, "DELETE");
  return response?.message || "Delivery invoice deleted.";
}

/** Accounting corrects a delivery invoice: the amount agreed (not rate x cartons), cartons, transporter inv. no., date, notes. */
export async function updateDeliveryInvoice(
  id: string,
  data: { total_amount?: number; number_of_cartons?: number | null; transporter_invoice_number?: string | null; invoice_date?: string; notes?: string | null }
): Promise<{ invoice: DeliveryInvoice; message: string }> {
  const response = await apiCall<{ delivery_invoice: DeliveryInvoice; message: string }>(`/delivery-invoices/${id}`, "PUT", data);
  return { invoice: response.delivery_invoice, message: response.message };
}

export async function cancelDeliveryInvoice(id: string): Promise<DeliveryInvoice> {
  const response = await apiCall<{ delivery_invoice: DeliveryInvoice }>(`/delivery-invoices/${id}/cancel`, "POST");
  return response.delivery_invoice;
}

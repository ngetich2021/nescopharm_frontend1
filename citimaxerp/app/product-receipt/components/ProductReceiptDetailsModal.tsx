"use client";
import { displayDate, displayDateTime } from "@/lib/date-format"
import { usePermissions } from "@/hooks/use-permissions"
import { History } from "lucide-react"
import { useState } from "react";
import * as React from "react";
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from "@/components/ui/sheet";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Separator } from "@/components/ui/separator";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { getProductReceipt, productReceiptExport, shortReceiptNumber, ProductReceiptApiResponse } from "@/lib/productreceipt";
import { exportTable } from "@/lib/table-export";
import { useAuth } from "@/lib/auth-context";
import { ExportMenu } from "@/components/export-menu";
import { Package, User, Store, FileText, Calendar, Hash, Eye, Edit, Download, Undo2 } from "lucide-react";
import { formatCurrency, cn } from "@/lib/utils";
import { DocumentViewerModal } from "./DocumentViewerModal";

interface ProductReceiptDetailsModalProps {
  open: boolean;
  onOpenChange: (v: boolean) => void;
  receiptId: string | null;
  onEdit?: (receiptId: string) => void;
  onDebitNote?: (receipt: { id: string; product_receipt_number?: string }) => void;
}

export function ProductReceiptDetailsModal({
  open,
  onOpenChange,
  receiptId,
  onEdit,
  onDebitNote,
}: ProductReceiptDetailsModalProps) {
  const [loading, setLoading] = useState(false);
  const [data, setData] = useState<ProductReceiptApiResponse | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [documentViewerOpen, setDocumentViewerOpen] = useState(false);
  const { userProfile } = useAuth();
  const { hasPermission, isAdmin } = usePermissions();
  const canEdit = isAdmin() || hasPermission("can_update_product_receipts");

  React.useEffect(() => {
    if (open && receiptId) {
      setLoading(true);
      setError(null);
      getProductReceipt(receiptId)
        .then((response) => {
          setData(response);
        })
        .catch((error) => {
          console.error('Error fetching receipt:', error);
          setError("Failed to load receipt details");
        })
        .finally(() => setLoading(false));
    } else if (!open) {
      setData(null);
      setError(null);
    }
  }, [open, receiptId]);

  const receipt = data?.receipt;
  const totalValue = receipt?.product_receipt_items?.reduce((sum, item) => {
    return sum + (parseFloat(item.unit_price) * item.quantity);
  }, 0) || 0;

  const handleDownload = async () => {
    if (!receipt?.document_url) return;
    
    try {
      const response = await fetch(receipt.document_url);
      const blob = await response.blob();
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `receipt-${receipt.product_receipt_number || receipt.reference_number}-document`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.URL.revokeObjectURL(url);
    } catch (error) {
      console.error('Download failed:', error);
      // Fall back to a plain link download (stays on this page)
      const a = document.createElement('a');
      a.href = receipt.document_url;
      a.download = '';
      document.body.appendChild(a);
      a.click();
      a.remove();
    }
  };

  const handleEdit = () => {
    if (receiptId && onEdit) {
      onEdit(receiptId);
      onOpenChange(false);
    }
  };

  const getDocumentTypeBadge = (documentType: string) => {
    switch (documentType?.toLowerCase()) {
      case "purchase_order":
        return <Badge variant="secondary" className="bg-blue-100 text-blue-800">Purchase Order</Badge>;
      case "invoice":
        return <Badge variant="secondary" className="bg-green-100 text-green-800">Invoice</Badge>;
      case "delivery_note":
        return <Badge variant="secondary" className="bg-purple-100 text-purple-800">Delivery Note</Badge>;
      case "manual":
        return <Badge variant="secondary" className="bg-orange-100 text-orange-800">Manual</Badge>;
      default:
        return <Badge variant="secondary">{documentType}</Badge>;
    }
  };

  return (
    <>
      <Sheet open={open} onOpenChange={onOpenChange}>
        <SheetContent className="sm:max-w-lg md:max-w-xl lg:max-w-4xl flex flex-col h-full">
          <SheetHeader className="border-b border-gray-200 pb-4">
            <SheetTitle className="flex items-center gap-2">
              <Package className="h-5 w-5 text-blue-600" />
              Product Receipt Details
            </SheetTitle>
            <SheetDescription>
              {receipt?.product_receipt_number ? (
                <>View details for receipt {shortReceiptNumber(receipt.product_receipt_number)}</>
              ) : (
                "Loading receipt details..."
              )}
            </SheetDescription>
          </SheetHeader>

          <div className="flex-1 overflow-y-auto py-6 space-y-6">
            {loading ? (
              <div className="py-12 text-center text-muted-foreground">
                <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-gray-900 mx-auto mb-4"></div>
                Loading receipt details...
              </div>
            ) : error ? (
              <div className="py-12 text-center">
                <div className="text-red-500 mb-2">{error}</div>
              </div>
            ) : receipt ? (
              <>
                {/* Receipt Overview */}
                <Card>
                  <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                      <Package className="h-5 w-5 text-blue-600" />
                      Receipt Overview
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                      <div className="space-y-3">
                        <div className="flex justify-between">
                          <span className="text-gray-600 flex items-center gap-1">
                            <Hash className="h-4 w-4" />
                            Receipt Number
                          </span>
                          <span className="font-medium">{shortReceiptNumber(receipt.product_receipt_number)}</span>
                        </div>
                        <div className="flex justify-between">
                          <span className="text-gray-600 flex items-center gap-1">
                            <FileText className="h-4 w-4" />
                            Reference Number
                          </span>
                          <span className="font-medium">{receipt.reference_number}</span>
                        </div>
                        <div className="flex justify-between">
                          <span className="text-gray-600">Document Type</span>
                          <div>{getDocumentTypeBadge(receipt.document_type)}</div>
                        </div>
                      </div>
                      <div className="space-y-3">
                        <div className="flex justify-between">
                          <span className="text-gray-600 flex items-center gap-1">
                            <Store className="h-4 w-4" />
                            Store
                          </span>
                          <span className="font-medium">{receipt.store?.name || "-"}</span>
                        </div>
                        <div className="flex justify-between">
                          <span className="text-gray-600 flex items-center gap-1">
                            <User className="h-4 w-4" />
                            Received By
                          </span>
                          <span className="font-medium">
                            {[receipt.recipient?.first_name, receipt.recipient?.last_name]
                              .filter(Boolean)
                              .join(" ") || "Unknown"}
                          </span>
                        </div>
                        <div className="flex justify-between">
                          <span className="text-gray-600 flex items-center gap-1">
                            <Calendar className="h-4 w-4" />
                            Created At
                          </span>
                          <span className="font-medium">
                            {receipt.created_at ? displayDate(new Date(receipt.created_at)) : "-"}
                          </span>
                        </div>
                      </div>
                    </div>
                  </CardContent>
                </Card>

                {/* Supplier Information */}
                {receipt.supplier && (
                  <Card>
                    <CardHeader>
                      <CardTitle className="flex items-center gap-2">
                        <User className="h-5 w-5 text-green-600" />
                        Supplier Information
                      </CardTitle>
                    </CardHeader>
                    <CardContent>
                      <div className="space-y-3">
                        {receipt.supplier.name && (
                          <div className="flex justify-between">
                            <span className="text-gray-600">Name</span>
                            <span className="font-medium">{receipt.supplier.name}</span>
                          </div>
                        )}
                        {receipt.supplier.email && (
                          <div className="flex justify-between">
                            <span className="text-gray-600">Email</span>
                            <span className="font-medium">{receipt.supplier.email}</span>
                          </div>
                        )}
                        {receipt.supplier.phone && (
                          <div className="flex justify-between">
                            <span className="text-gray-600">Phone</span>
                            <span className="font-medium">{receipt.supplier.phone}</span>
                          </div>
                        )}
                        {receipt.supplier.contact_person && (
                          <div className="flex justify-between">
                            <span className="text-gray-600">Contact Person</span>
                            <span className="font-medium">{receipt.supplier.contact_person}</span>
                          </div>
                        )}
                      </div>
                    </CardContent>
                  </Card>
                )}

                {/* Product Items */}
                <Card>
                  <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                      <Package className="h-5 w-5 text-purple-600" />
                      Product Items ({receipt.product_receipt_items?.length || 0})
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    <div className="space-y-4">
                      {receipt.product_receipt_items?.map((item, index) => (
                        <div key={index} className="border rounded-lg p-4 bg-gray-50">
                          <div className="flex justify-between items-start mb-2">
                            <div className="flex-1">
                              <h4 className="font-medium text-gray-900">
                                <span className="text-gray-500 tabular-nums mr-2">{index + 1}.</span>
                                {item.product?.name || `Product ${item.product_id}`}
                              </h4>
                              {item.variant && (
                                <p className="text-sm text-gray-600">
                                  Variant: {item.variant.name}
                                </p>
                              )}
                              {item.product?.sku && (
                                <p className="text-sm text-gray-500">SKU: {item.product.sku}</p>
                              )}
                            </div>
                            <div className="text-right">
                              <div className="font-semibold text-lg text-gray-900">
                                {formatCurrency(parseFloat(item.unit_price) * item.quantity)}
                              </div>
                              <div className="text-sm text-gray-500">
                                {item.quantity} × {formatCurrency(parseFloat(item.unit_price))}
                              </div>
                            </div>
                          </div>
                          
                          <div className="grid grid-cols-2 gap-4 text-sm">
                            <div>
                              <span className="text-gray-600">Quantity:</span>
                              <span className="ml-2 font-medium">{item.quantity}</span>
                            </div>
                            <div>
                              <span className="text-gray-600">Unit Price:</span>
                              <span className="ml-2 font-medium">{formatCurrency(parseFloat(item.unit_price))}</span>
                            </div>
                            {data?.line_batches?.[item.id] && (
                              <div className="col-span-2">
                                <span className="text-gray-600">Batch:</span>
                                <span className="ml-2 font-medium">
                                  {data.line_batches[item.id]!.batch_number} - {data.line_batches[item.id]!.in_stock.toLocaleString()} in stock,{" "}
                                  {data.line_batches[item.id]!.gone_out.toLocaleString()} sold/dispatched
                                </span>
                              </div>
                            )}
                            {item.expiry_date && (
                              <div className="col-span-2">
                                <span className="text-gray-600">Expiry Date:</span>
                                <span className="ml-2 font-medium">
                                  {displayDate(new Date(item.expiry_date))}
                                </span>
                              </div>
                            )}
                            {item.notes && (
                              <div className="col-span-2">
                                <span className="text-gray-600">Notes:</span>
                                <span className="ml-2 font-medium">{item.notes}</span>
                              </div>
                            )}
                          </div>
                        </div>
                      ))}
                    </div>
                    
                    <Separator className="my-4" />

                    <div className="flex justify-between items-center text-sm">
                      <span className="text-gray-600">Items Subtotal:</span>
                      <span>{formatCurrency(totalValue)}</span>
                    </div>
                    {(() => {
                      const importFields = [
                        { key: 'ppb_permit', label: 'PPB Permit' },
                        { key: 'idf', label: 'IDF' },
                        { key: 'railway_levy', label: 'Railway Levy' },
                        { key: 'transport_cost', label: 'Transport Cost' },
                        { key: 'clearing_agency_fee', label: 'Clearing Agency Fee' },
                        { key: 'other_clearing_cost', label: 'Other Clearing Cost' },
                        { key: 'certificate_of_conformity', label: 'Certificate of Conformity' },
                        { key: 'sgs_listing_approval', label: 'SGS Listing & Approval' },
                        { key: 'vat_on_clearing', label: 'VAT on Clearing' },
                        { key: 'vat_on_product', label: 'VAT on Product' },
                        { key: 'import_duty', label: 'Import Duty' },
                        { key: 'excise_duty', label: 'Excise Duty' },
                        { key: 'fob_price', label: 'FOB Price' },
                      ];
                      const totalImport = importFields.reduce((s, f) => s + (Number((receipt as any)[f.key]) || 0), 0);
                      const totalQty = receipt.product_receipt_items?.reduce((s: number, i: any) => s + (Number(i.quantity) || 0), 0) || 0;
                      const perItem = totalQty > 0 ? Math.round((totalImport / totalQty) * 100) / 100 : 0;
                      const hasImportCosts = totalImport > 0;
                      return (
                        <>
                          {importFields.filter(f => Number((receipt as any)[f.key]) > 0).map(f => (
                            <div key={f.key} className="flex justify-between items-center text-sm mt-1">
                              <span className="text-gray-600">{f.label}:</span>
                              <span>{formatCurrency(Number((receipt as any)[f.key]))}</span>
                            </div>
                          ))}
                          {hasImportCosts && (
                            <div className="flex justify-between items-center text-sm mt-1 font-medium">
                              <span className="text-gray-700">Import Cost Total ({totalQty} items x {formatCurrency(perItem)}/unit):</span>
                              <span>{formatCurrency(totalImport)}</span>
                            </div>
                          )}
                          <div className="flex justify-between items-center text-lg font-semibold mt-2">
                            <span>{hasImportCosts ? "Landed Total:" : "Total Value:"}</span>
                            <span className="text-green-600">
                              {formatCurrency(totalValue + totalImport)}
                            </span>
                          </div>
                        </>
                      );
                    })()}
                  </CardContent>
                </Card>

                {/* Edit history: every change made to the receipt after it was saved */}
                <Card>
                  <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                      <History className="h-5 w-5 text-amber-600" />
                      Edit History ({data?.edit_history?.length || 0})
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    {data?.edit_history && data.edit_history.length > 0 ? (
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="border-b text-left text-gray-600">
                            <th className="py-2 pr-3 w-12">S/No</th>
                            <th className="py-2 pr-3 whitespace-nowrap">Date</th>
                            <th className="py-2 pr-3">Edited By</th>
                            <th className="py-2">What Changed</th>
                          </tr>
                        </thead>
                        <tbody>
                          {data.edit_history.map((h, i) => (
                            <tr key={h.id} className="border-b last:border-0 align-top">
                              <td className="py-2 pr-3 tabular-nums">{i + 1}</td>
                              <td className="py-2 pr-3 whitespace-nowrap">{displayDateTime(h.at)}</td>
                              <td className="py-2 pr-3 whitespace-nowrap">{h.by}</td>
                              <td className="py-2">
                                <ul className="list-disc pl-4 space-y-0.5">
                                  {h.changes.map((c, j) => <li key={j}>{c}</li>)}
                                </ul>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    ) : (
                      <p className="text-sm text-muted-foreground">Not edited since it was received.</p>
                    )}
                  </CardContent>
                </Card>

                {/* Document Link */}
                {receipt.document_url && (
                  <Card>
                    <CardHeader>
                      <CardTitle className="flex items-center gap-2">
                        <FileText className="h-5 w-5 text-orange-600" />
                        Attached Document
                      </CardTitle>
                    </CardHeader>
                    <CardContent>
                      <div className="flex items-center justify-between">
                        <span className="text-gray-600">Document</span>
                        <div className="flex gap-2">
                          <Button
                            variant="outline"
                            size="sm"
                            onClick={handleDownload}
                            className="flex items-center gap-2"
                          >
                            <Download className="h-4 w-4" />
                            Download file
                          </Button>
                          <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setDocumentViewerOpen(true)}
                            className="flex items-center gap-2"
                          >
                            <Eye className="h-4 w-4" />
                            View Document
                          </Button>
                        </div>
                      </div>
                    </CardContent>
                  </Card>
                )}
              </>
            ) : (
              <div className="py-12 text-center">
                <p className="text-gray-500">No receipt data available</p>
              </div>
            )}
          </div>

          {receipt && (
            <SheetFooter className="border-t border-gray-200 pt-4">
              <div className="flex justify-between w-full">
                <div className="flex gap-2">
                  <Button
                    variant="outline"
                    onClick={() => onOpenChange(false)}
                  >
                    Close
                  </Button>
                  <ExportMenu
                    label="Download"
                    size="default"
                    onExport={(format) => exportTable(format, productReceiptExport(receipt), userProfile?.company)}
                  />
                </div>
                <div className="flex gap-2">
                {onDebitNote && (
                  <Button
                    variant="outline"
                    className="border-[#E30040] text-[#E30040] hover:bg-[#E30040]/10"
                    onClick={() => { onDebitNote({ id: receipt.id, product_receipt_number: receipt.product_receipt_number }); onOpenChange(false); }}
                  >
                    <Undo2 className="mr-2 h-4 w-4" />
                    Debit Note
                  </Button>
                )}
                {onEdit && canEdit && (
                  <Button
                    onClick={handleEdit}
                    className="bg-[#E30040] hover:bg-[#E30040]/90 text-white"
                  >
                    <Edit className="mr-2 h-4 w-4" />
                    Edit Receipt
                  </Button>
                )}
                </div>
              </div>
            </SheetFooter>
          )}
        </SheetContent>
      </Sheet>

      {/* Document Viewer Modal */}
      {receipt && (
        <DocumentViewerModal
          open={documentViewerOpen}
          onOpenChange={setDocumentViewerOpen}
          documentUrl={receipt.document_url || null}
          documentName={`Receipt ${receipt.product_receipt_number || receipt.reference_number} Document`}
          receiptNumber={receipt.product_receipt_number}
        />
      )}
    </>
  );
}
"use client"

import { use } from "react"
import { EtimsDocumentView } from "@/components/etims/etims-document-view"

/** The invoice as KRA's eTIMS prints it (shared with the credit note's eTIMS page). */
export default function EtimsInvoicePage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params)
  return <EtimsDocumentView id={id} kind="invoice" />
}

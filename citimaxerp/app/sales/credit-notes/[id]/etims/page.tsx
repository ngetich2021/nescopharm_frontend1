"use client"

import { use } from "react"
import { EtimsDocumentView } from "@/components/etims/etims-document-view"

/** The credit note as KRA's eTIMS prints it, with Print and Download (PDF), like the eTIMS invoice. */
export default function EtimsCreditNotePage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params)
  return <EtimsDocumentView id={id} kind="credit_note" />
}

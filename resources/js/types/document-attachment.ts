/** Lampiran pendukung dokumen (#2075). API tidak pernah mengirim path penyimpanannya. */
export interface DocumentAttachment {
    has_attachment: boolean;
    attachment_original_name: string | null;
}

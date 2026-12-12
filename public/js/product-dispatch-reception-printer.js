import { printTicketHtml } from "./ticket-print-frame.js";
import { createQrSvg } from "./qr-code.js?v=20261212-1";

function escapeHtml(value) {
  return String(value ?? "")
    .replaceAll("&", "&amp;")
    .replaceAll("<", "&lt;")
    .replaceAll(">", "&gt;")
    .replaceAll('"', "&quot;")
    .replaceAll("'", "&#039;");
}

function printableWeight(value) {
  const number = Number(value);
  return (Number.isFinite(number) ? number : 0).toLocaleString("es-CO", {
    minimumFractionDigits: 0,
    maximumFractionDigits: 3,
    useGrouping: false
  });
}

function qrPayload(ticket) {
  if (ticket.qr_payload) return String(ticket.qr_payload);
  return JSON.stringify({
    producto: ticket.product_name || "",
    peso_kg: Number(ticket.weight_kg || 0).toFixed(3),
    fecha: ticket.received_at || ""
  });
}

export function buildProductReceptionStickerHtml(ticket) {
  const productName = escapeHtml(ticket.product_name || "Producto");
  const weight = escapeHtml(printableWeight(ticket.weight_kg));
  const qr = createQrSvg(qrPayload(ticket));

  return `<!doctype html>
  <html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Etiqueta de recepción ${escapeHtml(ticket.code || "")}</title>
  <style>
    @page { size: 50mm 50mm; margin: 0; }
    * { box-sizing: border-box; }
    html, body { width: 50mm; height: 50mm; margin: 0; padding: 0; background: #fff; color: #000; }
    body { font-family: Arial, Helvetica, sans-serif; }
    .sticker { width: 50mm; height: 50mm; padding: 1mm 1.5mm; overflow: hidden; display: grid; grid-template-rows: 7.5mm 6.5mm 1fr; justify-items: center; align-items: center; text-align: center; }
    .product { width: 100%; max-height: 7.2mm; overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow-wrap: anywhere; font-size: 3mm; font-weight: 800; line-height: 1.02; }
    .weight { margin: 0; white-space: nowrap; font-size: 5.6mm; font-weight: 900; letter-spacing: -.3mm; line-height: 1; }
    .weight small { margin-left: .7mm; font-size: 3mm; font-weight: 800; letter-spacing: 0; }
    .qr { display: block; width: 31mm; height: 31mm; max-width: 100%; max-height: 100%; }
    @media print { html, body { width: 50mm; height: 50mm; } .sticker { break-inside: avoid; page-break-inside: avoid; } }
  </style></head><body>
    <main class="sticker">
      <div class="product">${productName}</div>
      <p class="weight">${weight}<small>kg</small></p>
      ${qr.replace('<svg ', '<svg class="qr" ')}
    </main>
  </body></html>`;
}

export function printProductReceptionSticker(ticket, options = {}) {
  const html = buildProductReceptionStickerHtml(ticket);
  return printTicketHtml(html, `Etiqueta de recepción ${ticket.code || "producto"}`, {
    focus: true,
    onSuccess: options.onSuccess,
    onError: options.onError,
    onAfterPrint: options.onAfterPrint
  });
}

import { printTicketHtml } from "./ticket-print-frame.js?v=20261215-1";

const stickerLogoUrl = new URL("../images/product-reception-sticker-logo.png", import.meta.url).href;

// Alturas en décimas de mm. Se reservan márgenes, dos espacios y la fila de producto y peso.
const availableHeight = 500 - 20 - 8 - 85;

export function receptionStickerSettings(settings, changedField) {
  function height(value, fallback, min, max) {
    return Number.isFinite(value) ? Math.min(max, Math.max(min, Math.round(value * 10))) : fallback;
  }

  let logo = height(settings?.logo_height_mm, 180, 80, availableHeight - 100);
  let barcode = height(settings?.barcode_height_mm, 207, 100, availableHeight - 80);
  if (changedField === "logo_height_mm") barcode = Math.min(barcode, availableHeight - logo);
  else logo = Math.min(logo, availableHeight - barcode);

  return {
    name: typeof settings?.name === "string" ? settings.name.trim() : "",
    logo_height_mm: logo / 10,
    barcode_height_mm: barcode / 10
  };
}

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

const EAN13_LEFT = [
  "0001101", "0011001", "0010011", "0111101", "0100011",
  "0110001", "0101111", "0111011", "0110111", "0001011"
];
const EAN13_CENTER = [
  "0100111", "0110011", "0011011", "0100001", "0011101",
  "0111001", "0000101", "0010001", "0001001", "0010111"
];
const EAN13_RIGHT = [
  "1110010", "1100110", "1101100", "1000010", "1011100",
  "1001110", "1010000", "1000100", "1001000", "1110100"
];
const EAN13_PARITY = [
  "LLLLLL", "LLGLGG", "LLGGLG", "LLGGGL", "LGLLGG",
  "LGGLLG", "LGGGLL", "LGLGLG", "LGLGGL", "LGGLGL"
];

function createEan13Svg(value) {
  const digits = String(value ?? "");
  if (!/^\d{13}$/.test(digits)) throw new Error("El ticket no tiene un código EAN-13 válido.");

  const data = digits.slice(0, 12);
  let checksum = 0;
  for (let index = 0; index < data.length; index += 1) {
    checksum += Number(data[index]) * (index % 2 === 0 ? 1 : 3);
  }
  if (String((10 - (checksum % 10)) % 10) !== digits[12]) {
    throw new Error("El código EAN-13 del ticket no pasó la validación.");
  }

  const parity = EAN13_PARITY[Number(digits[0])];
  let bits = "101";
  for (let index = 1; index <= 6; index += 1) {
    const digit = Number(digits[index]);
    bits += parity[index - 1] === "L" ? EAN13_LEFT[digit] : EAN13_CENTER[digit];
  }
  bits += "01010";
  for (let index = 7; index <= 12; index += 1) bits += EAN13_RIGHT[Number(digits[index])];
  bits += "101";

  const guardModules = new Set([0, 2, 46, 48, 92, 94]);
  const bars = [...bits].flatMap((bit, index) => bit === "1"
    ? [`<rect x="${10 + index}" y="0" width="1" height="${guardModules.has(index) ? 68 : 62}"/>`]
    : []).join("");

  return `<svg class="barcode" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 115 70" preserveAspectRatio="none" role="img" aria-label="Código de barras EAN-13">${bars}</svg>`;
}

function stickerMarkup(ticket, settings) {
  const { name, logo_height_mm: logoHeight, barcode_height_mm: barcodeHeight } = receptionStickerSettings(settings);
  const productName = escapeHtml(ticket.product_name || "Producto");
  const weight = escapeHtml(printableWeight(ticket.weight_kg));
  const barcode = createEan13Svg(ticket.barcode_value);

  return `<style>
    * { box-sizing: border-box; }
    .sticker { width: 50mm; height: 50mm; padding: 1mm 1.5mm; overflow: hidden; display: grid; grid-template-columns: 100%; grid-template-rows: ${logoHeight}mm 8.5mm ${barcodeHeight}mm; row-gap: .4mm; align-content: space-evenly; place-items: center; text-align: center; background: #fff; color: #000; font-family: Arial, Helvetica, sans-serif; }
    .sticker-heading { width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; gap: 1.5mm; overflow: hidden; }
    .sticker-logo { display: block; flex: none; height: 100%; width: auto; aspect-ratio: 395 / 420; object-fit: contain; }
    .sticker-name { min-width: 0; font-size: 4.5mm; font-weight: 800; line-height: 1.05; overflow-wrap: anywhere; text-wrap: balance; }
    .product-weight { width: 100%; height: 8.5mm; min-width: 0; display: flex; justify-content: center; align-items: center; gap: 2mm; }
    .product { width: auto; max-width: 25mm; max-height: 8.2mm; flex: 0 1 auto; overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow-wrap: anywhere; text-align: right; font-size: 4mm; font-weight: 800; line-height: 1.02; }
    .weight { margin: 0; white-space: nowrap; font-size: 7.2mm; font-weight: 900; letter-spacing: -.35mm; line-height: 1; }
    .weight small { margin-left: .7mm; font-size: 3.6mm; font-weight: 800; letter-spacing: 0; }
    .barcode { display: block; width: 34mm; height: 100%; fill: #000; shape-rendering: crispEdges; }
  </style>
    <main class="sticker">
      <div class="sticker-heading">
        <img class="sticker-logo" src="${escapeHtml(stickerLogoUrl)}" alt="Logo de Avícola Javier">
        ${name ? `<strong class="sticker-name">${escapeHtml(name)}</strong>` : ""}
      </div>
      <div class="product-weight">
        <div class="product">${productName}</div>
        <p class="weight">${weight}<small>kg</small></p>
      </div>
      ${barcode}
    </main>`;
}

function fitStickerName(root) {
  const name = root.querySelector(".sticker-name");
  if (!name) return;
  const height = name.parentElement.getBoundingClientRect().height;
  // Conserva las palabras completas salvo que una sola no quepa ni con la letra más pequeña.
  for (const [wrap, maxSize] of [["normal", 17], ["anywhere", 12]]) {
    name.style.overflowWrap = wrap;
    for (let size = maxSize; size >= 8; size--) {
      name.style.fontSize = `${size}px`;
      if (name.scrollWidth <= name.clientWidth && name.getBoundingClientRect().height <= height) return;
    }
  }
}

export function previewProductReceptionSticker(container, ticket, settings) {
  const preview = container.shadowRoot || container.attachShadow({ mode: "open" });
  preview.innerHTML = stickerMarkup(ticket, settings);
  fitStickerName(preview);
}

export function buildProductReceptionStickerHtml(ticket, settings) {
  return `<!doctype html>
  <html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title></title>
  <style>
    @page { size: 50mm 50mm; margin: 0; }
    html, body { width: 50mm; height: 50mm; margin: 0; padding: 0; overflow: hidden; }
    .sticker { break-inside: avoid; page-break-inside: avoid; }
  </style></head><body>${stickerMarkup(ticket, settings)}</body></html>`;
}

export function printProductReceptionSticker(ticket, options = {}) {
  const html = buildProductReceptionStickerHtml(ticket, options.settings);
  return printTicketHtml(html, `Etiqueta de recepción ${ticket.code || "producto"}`, {
    focus: true,
    onBeforePrint: fitStickerName,
    onSuccess: options.onSuccess,
    onError: options.onError,
    onAfterPrint: options.onAfterPrint
  });
}

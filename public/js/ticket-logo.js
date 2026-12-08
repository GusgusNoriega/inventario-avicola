import { apiRequest } from "./api-client.js";

export const DEFAULT_LOGO = new URL("../images/logo-avicola-negro.png", import.meta.url).href;
export const DEFAULT_WIDTH = 20;
export const LOGO_ENDPOINT = "/logo-tickets";

export function logoSource(settings) {
  return settings.png ? `data:image/png;base64,${settings.png}` : DEFAULT_LOGO;
}

export function ticketLogoHtml() {
  return `<img class="ticket-logo" src="${DEFAULT_LOGO}" alt="Logo de la empresa"
    style="display:block;width:${DEFAULT_WIDTH}mm;max-width:100%;max-height:55mm;height:auto;object-fit:contain;margin:0 auto 0.5mm">`;
}

export async function loadTicketLogo(view = null) {
  const endpoint = view
    ? `${LOGO_ENDPOINT}?view=${encodeURIComponent(view)}`
    : LOGO_ENDPOINT;
  const { data } = await apiRequest(endpoint, { signal: AbortSignal.timeout(10000) });
  if (!Number.isInteger(data?.width_mm)) throw new Error("No se pudo consultar el logo de tickets.");
  return data;
}

// Se consulta al imprimir para que las cajas abiertas también reciban los cambios.
export async function prepareTicketLogo(image, view = null) {
  const settings = await loadTicketLogo(view);
  if (settings.enabled === false) {
    image.style.display = "none";
    image.setAttribute("aria-hidden", "true");
    return settings;
  }

  image.style.display = "block";
  image.removeAttribute("aria-hidden");
  image.style.width = `${settings.width_mm}mm`;
  image.src = logoSource(settings);
  await image.decode();
  return settings;
}

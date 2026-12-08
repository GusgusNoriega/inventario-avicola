import { apiRequest } from "./api-client.js";
import { DEFAULT_LOGO, DEFAULT_WIDTH } from "./ticket-logo.js";

export const PRODUCT_DISPATCH_LOGO_ENDPOINT = "/despacho-productos/logo-tickets";

export async function loadProductDispatchTicketLogo(view = null) {
  const endpoint = view
    ? `${PRODUCT_DISPATCH_LOGO_ENDPOINT}?view=${encodeURIComponent(view)}`
    : PRODUCT_DISPATCH_LOGO_ENDPOINT;
  const { data } = await apiRequest(endpoint, { signal: AbortSignal.timeout(10000) });
  if (!Number.isInteger(data?.width_mm)) {
    throw new Error("No se pudo consultar el logo de Despacho de productos.");
  }
  return data;
}

export async function prepareProductDispatchTicketLogo(image, view = null) {
  const settings = await loadProductDispatchTicketLogo(view);
  if (settings.enabled === false) {
    image.style.display = "none";
    image.setAttribute("aria-hidden", "true");
    return settings;
  }

  image.style.display = "block";
  image.removeAttribute("aria-hidden");
  image.style.width = `${settings.width_mm || DEFAULT_WIDTH}mm`;
  image.src = settings.png ? `data:image/png;base64,${settings.png}` : DEFAULT_LOGO;
  await image.decode();
  return settings;
}

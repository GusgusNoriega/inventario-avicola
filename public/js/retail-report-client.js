import { normalizeRetailClientSearch } from "./retail-client-search.js";

export function bindRetailReportClient(station, search, select) {
  const [general, ...options] = select.options;
  const generalLabel = general.textContent;
  const choices = options.map(option => ({
    option,
    label: normalizeRetailClientSearch(option.textContent),
  }));

  function refresh(resetSelection = false) {
    const query = normalizeRetailClientSearch(search.value);
    const terms = query.replace(/\bventa al publico\b/g, "venta publico").split(" ");
    let count = 0;
    for (const { option, label } of choices) {
      const available = option.value !== "publico-2" || station.value !== "1";
      const matches = available && terms.every(term => label.includes(term));
      option.hidden = !matches;
      option.disabled = !matches;
      if (matches) count++;
    }

    // Una búsqueda incompleta nunca debe enviar el reporte general.
    select.required = Boolean(query);
    general.disabled = Boolean(query);
    general.textContent = !query ? generalLabel
      : count ? `Selecciona un cliente (${count})` : "Sin coincidencias";
    if (resetSelection || select.selectedOptions[0]?.disabled) select.value = "";
  }

  search.disabled = false;
  search.addEventListener("input", () => refresh(true));
  station.addEventListener("change", () => refresh());
  window.addEventListener("pageshow", () => refresh());
  refresh();
}

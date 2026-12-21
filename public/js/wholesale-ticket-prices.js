// El borrador compartido del puesto y la pantalla del cliente no guardan precios.
// Solo se conservan los cambios de esta pestaña para el usuario que los hizo.
export function createWholesalePrices(userId) {
  const key = `mayorista-1-precios:${userId}`;
  let drafts = {};
  try {
    drafts = JSON.parse(sessionStorage.getItem(key) || "{}") || {};
  } catch {
    // También se puede operar sin almacenamiento de sesión.
  }

  function defaults(truck, clients) {
    if (truck?.operationType !== "DESPACHO" || !truck.clientId || truck.registration) return {};
    const client = clients?.find((row) => String(row.id) === String(truck.clientId));
    return client?.dispatch_prices || {};
  }

  function overrides(truck) {
    const entry = drafts[truck.draftId];
    return entry?.client === truck.clientId ? entry.prices : {};
  }

  function price(truck, clients, code) {
    const rates = defaults(truck, clients);
    if (!Object.hasOwn(rates, code)) return null;
    return overrides(truck)[code] ?? rates[code] ?? "";
  }

  function change(truck, clients, code, value) {
    const rates = defaults(truck, clients);
    if (!Object.hasOwn(rates, code)) return;
    const prices = overrides(truck);
    if (Number(value) === Number(rates[code])) delete prices[code];
    else prices[code] = value;
    drafts[truck.draftId] = { client: truck.clientId, prices };
  }

  function reconcile(trucks, clients) {
    let removed = false;
    for (const truck of trucks) {
      const prices = overrides(truck);
      const rates = defaults(truck, clients);
      for (const code of Object.keys(prices)) {
        if (!Object.hasOwn(rates, code)) {
          delete prices[code];
          removed = true;
        }
      }
    }
    if (removed) save(trucks);
    return removed;
  }

  function save(trucks) {
    const next = {};
    for (const truck of trucks) {
      if (truck.registration || truck.operationType !== "DESPACHO") continue;
      const prices = overrides(truck);
      const used = new Set(truck.cages.map((cage) => cage.tipo.toUpperCase()));
      for (const code of Object.keys(prices)) {
        if (!used.has(code)) delete prices[code];
      }
      if (Object.keys(prices).length) next[truck.draftId] = { client: truck.clientId, prices };
    }
    drafts = next;
    try {
      if (Object.keys(drafts).length) sessionStorage.setItem(key, JSON.stringify(drafts));
      else sessionStorage.removeItem(key);
    } catch {
      // Los cambios siguen disponibles en memoria hasta cerrar el ticket.
    }
  }

  function manualPrices(truck, clients) {
    if (truck.registration) return {};
    const rates = defaults(truck, clients);
    const prices = overrides(truck);
    if (Object.keys(prices).some((code) => !Object.hasOwn(rates, code))) {
      throw new Error("Los permisos o el cliente cambiaron. Actualiza la vista y revisa los precios del ticket.");
    }
    return prices;
  }

  return { price, change, save, reconcile, manualPrices };
}

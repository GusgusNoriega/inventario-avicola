// El bloqueo se limita al puesto solicitado en este navegador.
export async function claimDispatchStation(station) {
  const key = "avicola:despacho:" + station;
  let active = true;
  function block(message) {
    if (!active) return false;
    active = false;
    const dialog = document.createElement("dialog");
    const text = document.createElement("p");
    text.textContent = message;
    const retry = document.createElement("button");
    retry.type = "button";
    retry.textContent = "Volver a comprobar";
    retry.onclick = () => location.reload();
    dialog.addEventListener("cancel", (event) => event.preventDefault());
    dialog.append(text, retry);
    document.body.append(dialog);
    dialog.showModal();
    return false;
  }
  const inUse = "Esta estación ya está abierta en otra pestaña. Usa la pestaña original o ciérrala antes de continuar aquí.";
  const unavailable = "No se pudieron proteger los borradores. Verifica el almacenamiento de este navegador.";
  let owns = () => active;
  let release;
  try {
    if (navigator.locks?.request) {
      const granted = await new Promise((resolve, reject) => {
        navigator.locks.request(key, { ifAvailable: true }, (lock) => {
          resolve(Boolean(lock));
          if (lock) return new Promise((done) => { release = done; });
        }).catch(reject);
      });
      if (!granted) block(inUse);
    } else {
      // LAN installations over HTTP may lack Web Locks. Never write after losing the lease.
      const owner = Date.now() + "-" + Math.random();
      const read = () => JSON.parse(localStorage.getItem(key) || "null");
      const renew = () => localStorage.setItem(key, JSON.stringify({ owner, until: Date.now() + 90000 }));
      const previous = read();
      if (previous?.until > Date.now()) {
        block(inUse);
      } else {
        renew();
        owns = () => {
          if (!active) return false;
          try { return read()?.owner === owner || block(inUse); }
          catch { return block(unavailable); }
        };
        const timer = setInterval(() => { if (owns()) renew(); }, 20000);
        addEventListener("storage", (event) => { if (event.key === key) owns(); });
        release = () => {
          clearInterval(timer);
          if (read()?.owner === owner) localStorage.removeItem(key);
        };
      }
    }
  } catch {
    block(unavailable);
  }
  if (!active) throw new Error("Estación de despacho bloqueada");
  addEventListener("pagehide", () => {
    active = false;
    release();
  }, { once: true });
  addEventListener("pageshow", (event) => { if (event.persisted) location.reload(); });
  return owns;
}

export function confirmNewDraft(error) {
  const conflict = error?.data?.errors?.draft_id?.[0];
  if (!conflict || error.status !== 422) return false;
  return window.confirm(conflict + "\n\n¿Ya verificaste que estas pesadas son otra operación? Aceptar conserva la lista con un identificador nuevo. No se guardará ni imprimirá hasta que vuelvas a registrar. Cancelar conserva el borrador actual.");
}

function sameWeight(a, b) {
  return Number.isFinite(a) && Number.isFinite(b) && Math.abs(a - b) < 0.0005;
}

function ticketMismatch(ticket, draftId, operation, count) {
  if (!ticket?.id || !ticket.code || !ticket.registered_at) return "La respuesta del servidor está incompleta.";
  if (ticket.draft_id !== draftId) return "El identificador del borrador no coincide.";
  if (ticket.status !== "CERRADO") return "El ticket no está cerrado.";
  if (ticket.operation_type !== operation) return "El tipo de operación no coincide.";
  if (!count || !Array.isArray(ticket.weighings) || ticket.weighings.length !== count) {
    return "La cantidad de pesadas no coincide.";
  }
  for (const [i, row] of ticket.weighings.entries()) {
    // Algunos controladores de base de datos devuelven el BIGINT como texto.
    if (row?.number !== i + 1 && row?.number !== String(i + 1)) {
      return `El número de la pesada ${i + 1} no coincide.`;
    }
    if (!(row.net_weight_kg > 0) || !sameWeight(row.gross_weight_kg - row.tare_weight_kg, row.net_weight_kg)) {
      return `Revisa el bruto, la tara y el neto de la pesada ${i + 1} en el servidor.`;
    }
  }
  return null;
}

function retailNumber(value) {
  return typeof value === "number" || (typeof value === "string" && /^\d+(?:\.\d+)?$/.test(value))
    ? Number(value)
    : NaN;
}

export function matchesRetailTicket(ticket, list, response) {
  if (!ticket?.draft_id || !Array.isArray(ticket.weighings)) return false;
  // Solo se acepta un cambio de borrador si el servidor vinculó todas las capturas en orden.
  if (response?.capture_ids !== undefined || ticket.draft_id !== list.draftId) {
    if (response?.requested_draft_id !== list.draftId || !Array.isArray(response.capture_ids)
      || response.capture_ids.length !== list.items.length
      || !list.items.every((item, i) => typeof item.id === "string" && item.id
        && item.id.toLowerCase() === response.capture_ids[i])) return false;
  }
  const rows = ticket.weighings.map((row) => ({
    ...row,
    number: retailNumber(row?.number),
    read_weight_kg: retailNumber(row?.read_weight_kg),
    gross_weight_kg: retailNumber(row?.gross_weight_kg),
    tare_weight_kg: retailNumber(row?.tare_weight_kg),
    net_weight_kg: retailNumber(row?.net_weight_kg)
  }));
  return !ticketMismatch({ ...ticket, weighings: rows }, ticket.draft_id, list.operationType, list.items.length)
    && ticket.channel === "MINORISTA"
    && Number(ticket.client?.id || 0) === Number(list.clientId || 0)
    && rows.every((row, i) => {
      const item = list.items[i];
      return row.chicken_type_code === item.chickenTypeCode
        && row.tray_type_code === item.trayTypeCode && row.adjustment?.code === item.adjustmentCode
        && retailNumber(row.birds_per_tray) === retailNumber(item.birdsPerTray)
        && retailNumber(row.tray_count) === retailNumber(item.trayCount)
        && sameWeight(row.read_weight_kg, retailNumber(item.readWeight))
        && sameWeight(row.gross_weight_kg, retailNumber(item.grossWeight))
        && sameWeight(row.tare_weight_kg, retailNumber(item.tareWeight))
        && sameWeight(row.net_weight_kg, retailNumber(item.netWeight));
    });
}

export function matchesWholesaleTicket(ticket, payload, cages) {
  return wholesaleTicketMismatch(ticket, payload, cages) === null;
}

export function wholesaleTicketMismatch(ticket, payload, cages) {
  const mismatch = ticketMismatch(ticket, payload.draft_id, payload.operation_type, cages.length);
  if (mismatch) return mismatch;
  if (ticket.destination?.type !== payload.destination.type
    || Number(ticket.destination.id) !== payload.destination.id || !ticket.destination.name) {
    return "El destino del ticket no coincide o está incompleto.";
  }
  for (const [i, row] of ticket.weighings.entries()) {
    const sent = payload.weighings[i];
    if (row.chicken_type_code !== sent.chicken_type_code || row.chicken_condition !== sent.chicken_condition) {
      return `El tipo o la condición del pollo no coincide en la pesada ${i + 1}.`;
    }
    const manualPrice = payload.manual_prices?.[sent.chicken_type_code];
    if (manualPrice !== undefined && Number(row.price_kg) !== Number(manualPrice)) {
      return `El precio del producto no coincide en la pesada ${i + 1}.`;
    }
    if (row.birds_per_cage !== sent.birds_per_cage || row.cage_count !== sent.cage_count) {
      return `La cantidad de aves por java o de javas no coincide en la pesada ${i + 1}.`;
    }
    if (!sameWeight(row.read_weight_kg, sent.read_weight_kg)
      || !sameWeight(row.gross_weight_kg, sent.gross_weight_kg)
      || !sameWeight(row.tare_weight_kg, cages[i].taraTotalKg)
      || !sameWeight(row.net_weight_kg, cages[i].pesoNetoKg)) {
      return `Los pesos de la pesada ${i + 1} no coinciden con la columna.`;
    }
  }
  return null;
}

export function wholesalePrintData(ticket) {
  const codes = { POLLO_VIVO: "PV", POLLO_MUERTO: "PM", POLLO_PELADO: "PP", POLLO_BENEFICIADO: "PB" };
  return {
    code: ticket.code,
    channel: "MAYORISTA",
    sourceModule: ticket.source_module,
    operationType: ticket.operation_type,
    destinationName: ticket.destination.name,
    ticketTitle: ticket.ticket_title,
    ticketMessage: ticket.ticket_message,
    emittedAt: ticket.registered_at,
    delivery: ticket.delivery,
    records: ticket.weighings.map((row) => ({
      typeCode: codes[row.chicken_type_code] || row.chicken_type_code,
      birdsPerCage: row.birds_per_cage,
      cages: row.cage_count,
      grossWeight: row.gross_weight_kg,
      tareWeight: row.tare_weight_kg,
      netWeight: row.net_weight_kg,
      priceKg: row.price_kg,
      amount: row.amount
    }))
  };
}

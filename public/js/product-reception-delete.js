const validBarcode = value => /^99\d{11}$/.test(value);

export function receptionDeleteAction(ticket) {
  const barcode = ticket.barcode_value ?? ticket.barcode;
  if (!validBarcode(barcode)) return "";
  const locked = Boolean(ticket.dispatch_code);
  const icon = locked
    ? '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>'
    : '<path d="M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/>';
  const label = locked ? "Ver despacho de la etiqueta" : "Eliminar ticket de recepción";
  return `<button type="button" class="prd-button${locked ? " is-locked" : ""}" data-delete-receipt="${barcode}"
    aria-haspopup="dialog" aria-controls="prdDialog" aria-label="${label} ${barcode}" title="${label}">
    <svg viewBox="0 0 24 24" aria-hidden="true">${icon}</svg><span>${locked ? "Despachada" : "Eliminar"}</span>
  </button>`;
}

export function bindReceptionDeletion(root, apiRequest, onDeleted) {
  const find = name => root.querySelector(`#prd${name}`);
  const dialog = find("Dialog");
  const cancel = find("Cancel");
  const confirm = find("Confirm");
  const error = find("Error");
  let barcode = null;
  let pending = false;

  function showStatus(dispatchCode) {
    const locked = Boolean(dispatchCode);
    find("Title").textContent = locked ? "Etiqueta despachada" : "Eliminar ticket de recepción";
    find("Notice").textContent = locked
      ? `Esta etiqueta ya salió en el ticket ${dispatchCode}. No se puede eliminar mientras el despacho esté vigente.`
      : "Se descontará esta pesada de las entradas y el código de barras dejará de ser válido. Si solo falló la impresión, puedes cancelar y reimprimir la etiqueta desde Recibir productos.";
    cancel.textContent = locked ? "Cerrar" : "Cancelar";
    confirm.hidden = locked;
    error.hidden = true;
  }

  dialog.addEventListener("cancel", event => {
    if (pending) event.preventDefault();
  });
  cancel.addEventListener("click", () => {
    if (!pending) dialog.close();
  });
  confirm.addEventListener("click", async () => {
    if (!dialog.open || pending || confirm.hidden || !validBarcode(barcode)) return;
    pending = cancel.disabled = confirm.disabled = true;
    confirm.textContent = "Eliminando…";
    error.hidden = true;
    let response;
    try {
      response = await apiRequest(`/despacho-productos/recepciones/codigo-barras/${barcode}`, { method: "DELETE" });
      if (!response?.message) throw new Error("No se pudo confirmar la eliminación. Actualiza la lista.");
    } catch (failure) {
      if (failure.status === 409 && failure.data?.dispatch_code) {
        showStatus(failure.data.dispatch_code);
      } else {
        error.textContent = failure.message || "No se pudo eliminar el ticket. Vuelve a intentarlo.";
        error.hidden = false;
      }
      return;
    } finally {
      pending = cancel.disabled = confirm.disabled = false;
      confirm.textContent = "Eliminar ticket";
    }
    dialog.close();
    await onDeleted(barcode, response.message);
  });

  return (ticket, date, weight = ticket?.weight_kg) => {
    if (!ticket || dialog.open || pending) return;
    barcode = ticket.barcode_value ?? ticket.barcode;
    if (!validBarcode(barcode)) return;
    find("Product").textContent = ticket.product_name;
    find("Weight").textContent = `${weight} kg`;
    find("Code").textContent = [ticket.code, date].filter(Boolean).join(" · ");
    find("Barcode").textContent = barcode;
    showStatus(ticket.dispatch_code);
    dialog.showModal();
  };
}

import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { setImmediate as settle } from "node:timers/promises";
import vm from "node:vm";
import { createUuid, currencyLabel, escapeHtml, formatMoney as dispatchMoney, priceModeLabel } from "../../public/js/despacho-productos-despacho-utils.js";

const source = readFileSync(new URL("../../public/js/despacho-productos-camiones.js", import.meta.url), "utf8");
const [first, second, third] = ["9900000000011", "9900000000028", "9900000000035"];
const item = barcode => ({
  barcode, id: Number(barcode.slice(2, 12)), code: "REC-" + barcode.slice(4, 12),
  product_id: 1, product_name: "Pavo", weight_kg: 1.125, weight_source: "MANUAL", unit_price: 2, amount: 2.25,
  branch: { id: 1, name: "Principal", timezone: "America/Lima" },
  received_at: "2026-12-15T17:15:00Z", creator_name: "Rosa"
});

// Ejercita los controladores de la vista con respuestas de red diferidas y sin impresora real.
async function fixture(saved = [], preferences = new Map(), userId = "42") {
  let focused;
  function element() {
    const children = new Map();
    const handlers = new Map();
    const classes = new Set();
    return {
      value: "", dataset: {}, parentElement: {},
      style: { setProperty() {} },
      classList: {
        toggle: (name, value) => value ? classes.add(name) : classes.delete(name),
        contains: name => classes.has(name),
        add: name => classes.add(name),
        remove: name => classes.delete(name)
      },
      querySelector(selector) {
        if (!children.has(selector)) children.set(selector, element());
        return children.get(selector);
      },
      querySelectorAll: () => [],
      setAttribute(name, value) { this[name] = value; },
      focus() { focused = this; },
      showModal() { this.open = true; },
      close() { this.open = false; this.emit("close"); },
      addEventListener(type, handler) { handlers.set(type, handler); },
      emit(type, event = {}) { handlers.get(type)({ target: this, ...event }); }
    };
  }
  const document = element();
  const get = id => document.querySelector("#" + id);
  const cards = [element(), element(), element()];
  get("truckDispatch").dataset.userId = userId;
  get("truckDispatch").querySelectorAll = () => cards;
  const query = document.querySelector;
  document.querySelector = selector => selector === "dialog[open]"
    ? ["truckDestination", "truckConfirm", "truckScanIssue", "pddNumericKeypad"].some(id => get(id).open)
    : query(selector);
  const requests = [];
  const printed = [];
  let commit;
  const context = {
    document, window: { setInterval() {}, setTimeout }, createUuid, currencyLabel, escapeHtml, dispatchMoney, priceModeLabel,
    claimDispatchStation: async () => () => true,
    localStorage: {
      getItem: key => key.includes("truck-v1-") ? JSON.stringify(saved) : preferences.get(key),
      setItem(key, value) {
        if (key.includes("truck-v1-")) saved = JSON.parse(value);
        else preferences.set(key, value);
      }
    },
    bindProductDispatchNumericKeypad({ inputs }) {
      return { open(input) {
        commit = inputs.find(binding => binding.input === input).onCommit;
        get("pddNumericKeypad").showModal();
      } };
    },
    bindReceptionPager: (grid, render) => (items, empty) => {
      grid.innerHTML = items.length ? items.map(render).join("") : empty;
    },
    apiRequest(path, options) {
      if (path.endsWith("/catalogo")) {
        return Promise.resolve({ data: { branch: { id: 1, name: "Principal", timezone: "America/Lima" }, clients: [{ id: 7, name: "Mercado" }] } });
      }
      return new Promise((resolve, reject) => {
        requests.push({ path, body: options?.body && JSON.parse(options.body), resolve, reject });
      });
    },
    printProductDispatchTicket(ticket, options) {
      printed.push(ticket);
      options.onSuccess();
      options.onAfterPrint();
    }
  };
  await vm.runInNewContext(`(async () => { ${source.replace(/^import .*$/gm, "")} })()`, context);
  await settle();
  function key(key) {
    let prevented = false;
    document.emit("keydown", { key, preventDefault() { prevented = true; } });
    return prevented;
  }
  function tap(index, action, barcode, row = null) {
    const button = action && cards[index].querySelector(`[data-action=${action}]`);
    if (button) button.dataset = { action, barcode };
    const targets = { button, ".truck-item": row };
    cards[index].emit("click", { target: { closest: selector => targets[selector] ?? null } });
  }
  function reviewPrice(barcode, action = "edit-price") {
    get("truckPriceList").emit("click", { target: { closest: () => ({ dataset: { action, barcode } }) } });
  }
  function setPrice(price) {
    assert.equal(get("pddNumericKeypad").open, true);
    commit(price);
    get("pddNumericKeypad").close();
  }
  return {
    get, cards, requests, printed, commit: value => commit(value), reviewPrice, setPrice, tap, key,
    scan: value => [...value].forEach(key),
    focused: () => focused, drafts: () => saved
  };
}

test("la letra grande conserva las cargas, se recuerda solo para el usuario y devuelve el foco al lector", async () => {
  const saved = [{ items: [item(first)] }];
  const preferences = new Map();
  const { get, drafts, focused } = await fixture(saved, preferences);
  assert.match(get("truckClock").textContent, /\d{1,2}:\d{2}/);
  assert.equal(get("truckTextSize")["aria-pressed"], "false");
  get("truckTextSize").emit("click");
  assert.equal(get("truckTextSize")["aria-pressed"], "true");
  assert.equal(get("truckDispatch").classList.contains("is-large"), true);
  assert.equal(focused(), get("truckScanner"));
  assert.deepEqual(drafts(), saved);
  const restored = await fixture(saved, preferences);
  const other = await fixture([], preferences, "83");
  assert.equal(restored.get("truckTextSize")["aria-pressed"], "true");
  assert.equal(other.get("truckTextSize")["aria-pressed"], "false");
  restored.get("truckTextSize").emit("click");
  assert.equal(restored.get("truckDispatch").classList.contains("is-large"), false);
});

test("cada escaneo conserva su carga y una repetición en vuelo no desvía ni bloquea el siguiente código", async () => {
  const { scan, key, tap, requests, cards, get, drafts } = await fixture();
  scan(first);
  assert.equal(key("Tab"), true);
  tap(1);
  scan(first);
  assert.match(get("truckMessage").textContent, /carga 1/);
  assert.equal(get("truckScanner").value, "");
  scan(second);
  assert.equal(key("Enter"), true);
  scan(third);
  assert.equal(requests.length, 1);
  requests[0].resolve({ data: item(first) });
  await settle();
  assert.equal(cards[0].querySelector("[data-action=save]").disabled, true);
  assert.equal(cards[0].querySelector("[data-action=clear]").disabled, true);
  requests[1].resolve({ data: item(second) });
  await settle();
  requests[2].resolve({ data: item(third) });
  await settle();
  assert.deepEqual(requests.map(r => r.path.split("/").at(-1)), [first, second, third]);
  assert.deepEqual(drafts().map(load => load.items.map(i => i.barcode)), [[first], [second, third], []]);
  const html = cards[1].querySelector(".load-items").innerHTML;
  assert.ok(html.indexOf(third) < html.indexOf(second));
  assert.equal(get("truckScanIssue").open, true);
  assert.match(get("truckScanTitle").textContent, /carga 2/);
  assert.match(get("truckScanReason").textContent, /repetida.*carga 1/);
  assert.match(get("truckScanDetails").innerHTML, /REC-00000001/);
  get("truckScanIssue").close();
  assert.equal(cards[0].querySelector("[data-action=save]").disabled, false);
  scan(first);
  assert.equal(requests.length, 4);
  requests[3].resolve({ data: item(first) });
  await settle();
  assert.match(get("truckScanReason").textContent, /repetida.*carga 1/);
  assert.deepEqual(drafts().map(load => load.items.length), [1, 2, 0]);
  assert.equal(get("truckScanner").value, "");
});

test("el aviso de otra sucursal identifica la recepción y la salida, sin agregar la etiqueta ni mezclar las cargas", async () => {
  const { scan, key, tap, requests, get, drafts, focused } = await fixture();
  tap(2);
  scan(first);
  tap(1);
  scan(second);
  const ticket = {
    ...item(first), product_name: "Pavo <grande>", weight_source: "BALANZA_DESPACHO_PRODUCTOS", scale_reading_id: 77,
    branch: { id: 2, name: "Norte & Sur", code: "NS", timezone: "America/Lima" },
    dispatch: { code: "CM-42", list_number: 2, truck_reference: "ABC-123", registered_at: "2026-12-16T10:01:00Z" }
  };
  const message = "El ticket pertenece a otra sucursal (Norte & Sur).";
  requests[0].reject({ message, data: { barcode: first, reason: "other_branch", ticket } });
  await settle();
  requests[1].resolve({ data: item(second) });
  await settle();
  assert.deepEqual(drafts().map(load => load.items.length), [0, 1, 0]);
  assert.equal(get("truckScanIssue").open, true);
  assert.equal(get("truckScanReason").textContent, message);
  assert.match(get("truckScanTitle").textContent, /carga 3/);
  const html = get("truckScanDetails").innerHTML;
  for (const text of [first, "REC-00000001", "N.º 1", "Norte &amp; Sur", "NS", "Principal", "Pavo &lt;grande&gt;",
    "1.125 kg", "Rosa", "Balanza", "77", "12:15:00", "CM-42", "ABC-123", "Despachada", "S/ 2.25"]) {
    assert.ok(html.includes(text), text);
  }
  assert.equal(key("9"), false);
  get("truckScanIssue").close();
  assert.equal(focused(), get("truckScanner"));
  assert.equal(get("truckTarget").textContent, "Carga 2");
});

test("varios rechazos conservan su código y motivo y no heredan los datos del ticket anterior", async () => {
  const { scan, requests, get, drafts, focused } = await fixture();
  scan(first);
  scan(second);
  scan(third);
  requests[0].reject({ message: "Recepción eliminada.", data: {
    barcode: first, ticket: { ...item(first), deleted_at: "2026-12-16T14:42:00Z" }
  } });
  await settle();
  requests[1].reject({ message: "No existe un ticket.", data: { barcode: second, reception_id: 2, ticket: null } });
  await settle();
  requests[2].reject({ message: "No se pudo verificar la etiqueta." });
  await settle();
  assert.match(get("truckScanDetails").innerHTML, /Eliminada[\s\S]*9:42:00/);
  assert.match(get("truckScanContinue").textContent, /Siguiente aviso/);
  get("truckScanDetails").parentElement.scrollTop = 300;
  get("truckScanIssue").close();
  assert.equal(get("truckScanIssue").open, true);
  assert.equal(get("truckScanDetails").parentElement.scrollTop, 0);
  assert.match(get("truckScanReason").textContent, /No existe/);
  assert.ok(get("truckScanDetails").innerHTML.includes(second));
  assert.match(get("truckScanDetails").innerHTML, /N.º leído en el código<\/dt><dd>2/);
  assert.doesNotMatch(get("truckScanDetails").innerHTML, /Pavo|REC-|Eliminada/);
  get("truckScanIssue").close();
  assert.ok(get("truckScanDetails").innerHTML.includes(third));
  assert.match(get("truckScanReason").textContent, /No se pudo verificar/);
  assert.equal(get("truckScanContinue").textContent, "Volver al lector");
  get("truckScanIssue").close();
  assert.equal(focused(), get("truckScanner"));
  assert.deepEqual(drafts(), []);
});

test("un rechazo entre dos dígitos del siguiente escaneo deja terminar la lectura antes de mostrar el aviso", async () => {
  const { scan, requests, get, drafts } = await fixture();
  scan(first);
  scan(second.slice(0, 5));
  requests[0].reject({ message: "Etiqueta de otra sucursal." });
  await settle();
  assert.equal(get("truckScanner").value, second.slice(0, 5));
  scan(second.slice(5));
  requests[1].resolve({ data: item(second) });
  await settle();
  assert.deepEqual(drafts()[0].items.map(row => row.barcode), [second]);
  assert.equal(get("truckScanIssue").open, true);
  assert.match(get("truckScanDetails").innerHTML, /9900000000011/);
});

test("un código incompleto muestra lo leído y permite volver al escáner sin consultar ni modificar las cargas", async () => {
  const { scan, key, requests, get, focused } = await fixture();
  scan("99012");
  key("Enter");
  assert.match(get("truckScanReason").textContent, /13 dígitos/);
  assert.match(get("truckScanDetails").innerHTML, /99012/);
  assert.equal(requests.length, 0);
  get("truckScanIssue").close();
  assert.equal(focused(), get("truckScanner"));
});

test("tocar un producto selecciona su carga y muestra su nombre completo sin retirarlo", async () => {
  const name = "Pechuga de pollo deshuesada sin piel";
  const saved = [{}, { items: [{ ...item(first), product_name: name }] }];
  const { tap, get, focused, drafts } = await fixture(saved);
  tap(1, null, null, { querySelector: () => ({ textContent: name }) });
  assert.equal(get("truckTarget").textContent, "Carga 2");
  assert.equal(get("truckMessage").textContent, `Carga 2 · ${name}`);
  assert.equal(focused(), get("truckScanner"));
  assert.deepEqual(drafts(), saved);
});

test("asignar cliente selecciona la columna y el teclado manual devuelve el foco al lector", async () => {
  const { tap, key, get, requests, drafts, focused, commit } = await fixture();
  tap(2, "destination");
  assert.match(get("truckDestinationTitle").textContent, /3/);
  assert.equal(key("9"), false);
  get("truckClients").emit("click", { target: { closest: () => ({ dataset: { clientId: "7" } }) } });
  get("truckReference").value = "ABC-123";
  get("truckApply").emit("click");
  assert.equal(get("truckTarget").textContent, "Carga 3");
  assert.equal(focused(), get("truckScanner"));
  get("truckKeyboard").emit("click");
  assert.equal(key("9"), false);
  commit(first);
  get("pddNumericKeypad").close();
  requests[0].resolve({ data: item(first) });
  await settle();
  assert.equal(drafts()[2].clientId, 7);
  assert.equal(drafts()[2].truckReference, "ABC-123");
  assert.equal(drafts()[2].items[0].barcode, first);
  assert.equal(focused(), get("truckScanner"));
});

test("cancelar el vaciado conserva la carga y confirmarlo solo vacía la elegida", async () => {
  const { tap, get, drafts, requests, focused } = await fixture([{ items: [item(first)] }, { items: [item(second)] }]);
  tap(1, "clear");
  assert.equal(get("truckConfirm").open, true);
  assert.equal(get("truckProceed").textContent, "Vaciar carga");
  get("truckConfirm").close();
  assert.equal(drafts()[1].items.length, 1);
  tap(1, "clear");
  get("truckProceed").emit("click");
  assert.deepEqual(drafts().map(load => load.items.length), [1, 0, 0]);
  assert.equal(get("truckTarget").textContent, "Carga 1");
  assert.equal(focused(), get("truckScanner"));
  assert.equal(requests.length, 0);
});

test("un fallo de guardado permite reintentar el mismo borrador y reimprimir sin registrar otra venta", async () => {
  const { tap, get, drafts, requests, printed, focused } = await fixture([{ items: [item(first)] }]);
  tap(0, "save");
  get("truckProceed").emit("click");
  get("truckProceed").emit("click");
  assert.equal(requests.length, 1);
  requests[0].reject({ data: { errors: { "items.0.barcode": ["Revisa la etiqueta."] } } });
  await settle();
  assert.equal(get("truckConfirm").open, true);
  assert.equal(get("truckPrompt").textContent, "Revisa la etiqueta.");
  assert.equal(drafts()[0].items.length, 1);
  get("truckProceed").emit("click");
  assert.deepEqual(requests[1].body, requests[0].body);
  requests[1].resolve({ data: {
    id: 18, code: "CM-18", station: 3, dispatch_type: "CAMIONES", draft_id: requests[1].body.draft_id,
    list_number: 1, weighings: [{ barcode: first }]
  } });
  await settle();
  assert.equal(drafts()[0].items.length, 0);
  get("truckReprint").emit("click");
  assert.equal(requests.length, 2);
  assert.deepEqual(printed.map(ticket => ticket.id), [18, 18]);
  assert.equal(focused(), get("truckScanner"));
});

test("un precio por producto alcanza escaneos anteriores y nuevos, solo en su carga y redondeando cada pesada", async () => {
  const egg = { ...item(third), product_id: 7, product_name: "Huevo", price_mode: "POR_UNIDAD", unit_price: 4, amount: 4 };
  const view = await fixture([{ items: [item(first), egg] }, { items: [item("9900000000042")] }]);
  const { tap, get, cards, scan, requests, drafts, focused } = view;
  tap(0, "edit-price", first);
  assert.equal(get("truckUnitPrice").value, "2");
  assert.match(get("truckUnitPrice").dataset.pddKeypadValueLabel, /por kg/);
  view.setPrice(2.12);
  assert.equal(focused(), get("truckScanner"));
  assert.equal(cards[0].querySelector("[data-amount]").textContent, "S/ 6.39");
  assert.equal(cards[1].querySelector("[data-amount]").textContent, "S/ 2.25");
  scan(second);
  requests[0].resolve({ data: item(second) });
  await settle();
  assert.equal(cards[0].querySelector("[data-amount]").textContent, "S/ 8.78");
  assert.equal(cards[0].querySelector(".load-items").innerHTML.match(/is-manual/g).length, 2);
  assert.deepEqual(drafts()[0].items.map(row => row.unit_price), [2, 4, 2]);

  const restored = await fixture(drafts());
  restored.tap(0, "save");
  assert.match(restored.get("truckSummary").innerHTML, /8\.78/);
  assert.equal(restored.get("truckPriceList").innerHTML.match(/data-action="edit-price"/g).length, 2);
  assert.match(restored.get("truckPriceList").innerHTML, /2 etiquetas · por kg/);
  restored.reviewPrice(third);
  assert.match(restored.get("truckUnitPrice").dataset.pddKeypadValueLabel, /por unidad/);
  restored.setPrice(6.1234);
  assert.match(restored.get("truckSummary").innerHTML, /10\.90/);
  assert.match(restored.get("truckPriceList").innerHTML, /6\.1234/);
  restored.get("truckProceed").emit("click");
  const { body, resolve } = restored.requests[0];
  assert.deepEqual(body.price_overrides, [
    { product_id: 1, unit_price: "2.1200" }, { product_id: 7, unit_price: "6.1234" }
  ]);
  assert.deepEqual(body.items.map(row => row.unit_price), ["2.0000", "4.0000", "2.0000"]);
  resolve({ data: {
    id: 8, station: 3, code: "CM-8", dispatch_type: "CAMIONES", draft_id: body.draft_id, list_number: 1,
    weighings: body.items.map(({ barcode }) => barcode === third
      ? { barcode, unit_price: 6.1234, amount: 6.12 }
      : { barcode, unit_price: 2.12, amount: 2.39 })
  } });
  await settle();
  restored.get("truckReprint").emit("click");
  assert.deepEqual(restored.printed.map(ticket => ticket.weighings[1].unit_price), [6.1234, 6.1234]);
  assert.deepEqual(restored.drafts()[0].priceOverrides, {});
});

test("cancelar el teclado conserva el precio y restablecer recupera el catálogo en todas las etiquetas", async () => {
  const { tap, get, reviewPrice, setPrice, drafts, requests } = await fixture([{ items: [item(first), item(second)] }]);
  tap(0, "save");
  reviewPrice(first);
  assert.match(get("truckUnitPrice").dataset.pddKeypadHint, /2 etiquetas/);
  setPrice(5);
  reviewPrice(first);
  assert.equal(get("truckUnitPrice").value, "5");
  get("pddNumericKeypad").close();
  assert.deepEqual(drafts()[0].priceOverrides, { 1: 5 });
  reviewPrice(first, "restore-price");
  assert.deepEqual(drafts()[0].priceOverrides, {});
  assert.match(get("truckSummary").innerHTML, /4\.50/);
  get("truckProceed").emit("click");
  assert.equal(requests[0].body.price_overrides, undefined);
});

test("un código de 13 dígitos y su Enter se descartan al editar el precio", async () => {
  const { tap, get, drafts, requests } = await fixture([{ items: [item(first)] }]);
  tap(0, "edit-price", first);
  const blocked = [];
  for (const key of ["2", "5", ...second, "Enter"]) {
    get("pddNumericKeypad").emit("keydown", {
      key, preventDefault() {}, stopImmediatePropagation() { blocked.push(key); }
    });
  }
  assert.deepEqual(blocked, [...second.slice(-3), "Enter"]);
  assert.match(get("pddNumericKeypadMessage").textContent, /Lectura ignorada/);
  assert.equal(get("truckUnitPrice").value, "2");
  assert.equal(drafts()[0].priceOverrides, undefined);
  assert.equal(requests.length, 0);
});

test("una respuesta con precio diferente al confirmado no imprime ni descarta el borrador", async () => {
  const { tap, get, requests, printed, drafts } = await fixture([{ items: [item(first)], priceOverrides: { 1: 3 } }]);
  tap(0, "save");
  get("truckProceed").emit("click");
  requests[0].resolve({ data: {
    id: 8, station: 3, code: "CM-8", dispatch_type: "CAMIONES", draft_id: requests[0].body.draft_id,
    list_number: 1, weighings: [item(first)]
  } });
  await settle();
  assert.match(get("truckPrompt").textContent, /no coincide/);
  assert.equal(printed.length, 0);
  assert.equal(drafts()[0].items.length, 1);
});

test("retirar la última etiqueta descarta el precio y un borrador no hereda precios de productos ausentes", async () => {
  const { tap, drafts } = await fixture([{ items: [item(first), item(second)], priceOverrides: { 1: 8, 2: 3 } }]);
  tap(0, "remove-item", first);
  assert.deepEqual(drafts()[0].priceOverrides, { 1: 8 });
  tap(0, "remove-item", second);
  assert.deepEqual(drafts()[0].priceOverrides, {});
});

test("el máximo de 100 etiquetas incluye las que aún está verificando el servidor", async () => {
  const items = Array.from({ length: 99 }, (_, i) => item(String(9900000010000 + i)));
  const { scan, requests, get, drafts } = await fixture([{ items }]);
  scan(first);
  scan(second);
  assert.match(get("truckMessage").textContent, /100 etiquetas/);
  requests[0].resolve({ data: item(first) });
  await settle();
  assert.equal(requests.length, 2);
  requests[1].resolve({ data: item(second) });
  await settle();
  assert.match(get("truckScanReason").textContent, /100 etiquetas/);
  assert.match(get("truckScanDetails").innerHTML, /REC-00000002/);
  assert.equal(drafts()[0].items.length, 100);
});

import test from "node:test";
import assert from "node:assert/strict";
import { bindReceptionDeletion, receptionDeleteAction } from "../../public/js/product-reception-delete.js";

const ticket = { barcode_value: "9900000000011", code: "REC-00000001", product_name: "Pollo <entero>", weight_kg: "1.100" };

function setup(apiRequest) {
  const fields = {};
  const root = {
    querySelector(id) {
      return fields[id] ??= {
        addEventListener(name, handler) { this[name] = handler; },
        showModal() { this.open = true; },
        close() { this.open = false; },
      };
    },
  };
  const deleted = [];
  const open = bindReceptionDeletion(root, apiRequest, (...args) => deleted.push(args));
  return { open, deleted, field: name => fields[`#prd${name}`] };
}

test("la selección muestra los datos del ticket y cancelar no solicita la eliminación", () => {
  const { open, field, deleted } = setup(() => assert.fail());
  open(ticket, "15/12/2026");
  assert.equal(field("Product").textContent, "Pollo <entero>");
  assert.equal(field("Weight").textContent, "1.100 kg");
  assert.equal(field("Code").textContent, "REC-00000001 · 15/12/2026");
  assert.equal(field("Barcode").textContent, ticket.barcode_value);
  field("Cancel").click();
  assert.equal(field("Dialog").open, false);
  assert.deepEqual(deleted, []);
  assert.equal(receptionDeleteAction({ barcode: '<script>' }), "");
});

test("dos toques generan una sola eliminación de la etiqueta elegida, sin cerrar durante el envío", async () => {
  const calls = [];
  let finish;
  const { open, deleted, field } = setup((url, options) => {
    calls.push([url, options.method]);
    return new Promise(resolve => { finish = resolve; });
  });
  open({ ...ticket, barcode_value: undefined, barcode: ticket.barcode_value });
  const result = field("Confirm").click();
  await field("Confirm").click();
  assert.equal(field("Cancel").disabled, true);
  let blocked = false;
  field("Dialog").cancel({ preventDefault() { blocked = true; } });
  assert.ok(blocked);
  assert.deepEqual(calls, [["/despacho-productos/recepciones/codigo-barras/9900000000011", "DELETE"]]);
  finish({ message: "Eliminada" });
  await result;
  assert.deepEqual(deleted, [[ticket.barcode_value, "Eliminada"]]);
  assert.equal(field("Dialog").open, false);
});

test("las etiquetas despachadas indican el ticket y un despacho concurrente también se protege", async () => {
  let attempts = 0;
  const { open, field, deleted } = setup(async () => {
    attempts++;
    throw Object.assign(new Error("Despachada"), { status: 409, data: { dispatch_code: "CM-22" } });
  });
  open({ ...ticket, dispatch_code: "CM-1" });
  assert.equal(field("Confirm").hidden, true);
  assert.match(field("Notice").textContent, /CM-1/);
  await field("Confirm").click();
  assert.equal(attempts, 0);
  field("Cancel").click();
  open(ticket);
  await field("Confirm").click();
  assert.equal(attempts, 1);
  assert.match(field("Notice").textContent, /CM-22/);
  assert.equal(field("Confirm").hidden, true);
  assert.deepEqual(deleted, []);
});

test("un fallo conserva el ticket y permite reintentar", async () => {
  const { open, field, deleted } = setup(async () => { throw new Error("Conexión interrumpida"); });
  open(ticket);
  await field("Confirm").click();
  assert.equal(field("Dialog").open, true);
  assert.equal(field("Error").textContent, "Conexión interrumpida");
  assert.equal(field("Confirm").disabled, false);
  assert.deepEqual(deleted, []);
});

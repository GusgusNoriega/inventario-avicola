import assert from "node:assert/strict";
import test from "node:test";
import { createWholesalePrices } from "../../public/js/wholesale-ticket-prices.js";
import { wholesaleTicketMismatch } from "../../public/js/dispatch-integrity.js";

const clients = [
  { id: 1, dispatch_prices: { POLLO_VIVO: "8.5000", PAVO: "10.0000" } },
  { id: 2, dispatch_prices: { POLLO_VIVO: "9.7500", PAVO: null } }
];

function ticket() {
  return {
    draftId: "a", operationType: "DESPACHO", clientId: "1",
    cages: [{ tipo: "pollo_vivo" }, { tipo: "pollo_vivo" }, { tipo: "pavo" }]
  };
}

test("la tarifa del cliente solo se reemplaza para ese producto y borrador", () => {
  const prices = createWholesalePrices("a");
  const first = ticket();
  const other = { ...ticket(), draftId: "b" };
  assert.equal(prices.price(first, clients, "POLLO_VIVO"), "8.5000");
  assert.deepEqual(prices.manualPrices(first, clients), {});
  prices.change(first, clients, "POLLO_VIVO", "9.1234");
  prices.change(first, clients, "POLLO_PELADO", "1.00");
  assert.equal(prices.price(first, clients, "POLLO_PELADO"), null);
  assert.equal(prices.price(first, clients, "PAVO"), "10.0000");
  assert.equal(prices.price(other, clients, "POLLO_VIVO"), "8.5000");
  assert.deepEqual(prices.manualPrices(first, clients), { POLLO_VIVO: "9.1234" });
  first.cages.shift();
  prices.save([first, other]);
  assert.equal(prices.price(first, clients, "POLLO_VIVO"), "9.1234");
  first.cages.shift();
  prices.save([first, other]);
  assert.deepEqual(prices.manualPrices(first, clients), {});
});

test("cambiar cliente, quitar el permiso o cerrar el ticket elimina el ajuste", () => {
  const prices = createWholesalePrices("b");
  const first = ticket();
  prices.change(first, clients, "PAVO", "12.50");
  first.clientId = "2";
  prices.save([first]);
  assert.deepEqual(prices.manualPrices(first, clients), {});
  assert.equal(prices.price(first, clients, "PAVO"), "");
  assert.equal(prices.price(first, clients, "POLLO_VIVO"), "9.7500");
  prices.change(first, clients, "POLLO_VIVO", "12.00");
  const revoked = [{ id: 2, dispatch_prices: {} }];
  assert.throws(() => prices.manualPrices(first, revoked), /permisos/);
  assert.equal(prices.reconcile([first], revoked), true);
  assert.equal(prices.price(first, revoked, "POLLO_VIVO"), null);
  assert.deepEqual(prices.manualPrices(first, revoked), {});
  prices.change(first, clients, "POLLO_VIVO", "12.00");
  first.registration = { id: 4 };
  prices.save([first]);
  assert.equal(prices.price(first, clients, "POLLO_VIVO"), null);
  assert.deepEqual(prices.manualPrices(first, clients), {});
});

test("el precio no aparece en traslados, devoluciones o tickets sin cliente", () => {
  const prices = createWholesalePrices("c");
  for (const change of [{ clientId: null }, { clientId: "destino-almacen-1" }, { operationType: "DEVOLUCION" }]) {
    assert.equal(prices.price({ ...ticket(), ...change }, clients, "PAVO"), null);
  }
});

test("la confirmación rechaza un precio manual que el servidor no guardó", () => {
  const row = {
    number: 1, chicken_type_code: "POLLO_VIVO", chicken_condition: "VIVO", birds_per_cage: 5,
    cage_count: 1, read_weight_kg: 19.7, gross_weight_kg: 19.7, tare_weight_kg: 7, net_weight_kg: 12.7
  };
  const saved = {
    id: 9, code: "T-9", operation_type: "DESPACHO", status: "CERRADO", draft_id: "a",
    registered_at: "2026-12-06T17:07:42Z", destination: { type: "CLIENTE", id: 1, name: "Cliente A" },
    weighings: [row]
  };
  const sent = { ...saved, manual_prices: { POLLO_VIVO: "9.7500" } };
  const cages = [{ taraTotalKg: 7, pesoNetoKg: 12.7 }];
  assert.match(wholesaleTicketMismatch(saved, sent, cages), /precio/);
  row.price_kg = 9.75;
  assert.equal(wholesaleTicketMismatch(saved, sent, cages), null);
});

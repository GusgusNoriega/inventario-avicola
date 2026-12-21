import test from "node:test";
import assert from "node:assert/strict";

import {
  buildRetailTicketPrintData,
  buildWeightControlTicketHtml
} from "../../public/js/ticket-printer.js";

function compactHtml(html) {
  return html.replace(/\s+/g, " ").trim();
}

test("el ticket mayorista usa tipografia grande y muestra el camion y chofer seleccionados", () => {
  const html = buildWeightControlTicketHtml({
    code: "T-20260723-001",
    operationType: "DESPACHO",
    destinationName: "Cliente de prueba",
    delivery: {
      vehicle: {
        id: 10,
        plate: "ABC-123"
      },
      driver: {
        id: 20,
        name: "María <Prueba>"
      }
    },
    records: [
      {
        typeCode: "PV",
        birdsPerCage: 10,
         cages: 2,
         grossWeight: 30,
         tareWeight: 14,
         netWeight: 16,
         priceKg: 9,
         amount: 144
      }
    ]
  }, "2026-07-23T12:30:00-05:00");

  assert.match(html, /<body class="wholesale-ticket">/);
  assert.match(html, /body \{[\s\S]*font-size: 18px;/);
  assert.match(html, /\.delivery \{[\s\S]*font-size: 17px;/);
  assert.match(html, /td \{[\s\S]*font-size: 17px;/);
  assert.match(html, /\.form-fields \{[\s\S]*font-size: 19px;/);
  assert.match(html, /CAMIÓN: ABC-123/);
  assert.match(html, /CHOFER: María &lt;Prueba&gt;/);
  assert.match(html, /<th>PB<\/th><th>TARA<\/th><th>PN<\/th>/);
  assert.doesNotMatch(html, /<th>LECT<\/th><th>MERM<\/th>/);
  assert.doesNotMatch(html, /RESUMEN MONETARIO|TOTAL TICKET/);
});

test("la reimpresión de pavo en Mayorista 1 conserva la tarifa del ticket", () => {
  const html = compactHtml(buildWeightControlTicketHtml({
    channel: "MAYORISTA",
    sourceModule: null,
    operationType: "DESPACHO",
    totalAmount: null,
    records: [{
      typeCode: "PAVO", grossWeight: 19, tareWeight: 9, netWeight: 10,
      priceKg: 14.2575, amount: 142.58
    }]
  }));

  assert.match(html, /PRECIO\/KG PAVO<\/span> <span>S\/ 14\.2575<\/span>/);
  assert.match(html, /TOTAL PAVO<\/span> <span>S\/ 142\.58<\/span>/);
});

test("el bloque de pavo solo aparece en despachos de Mayorista 1 con precio", () => {
  const turkey = { typeCode: "PAVO", netWeight: 10, priceKg: 15, amount: 150 };
  const ticket = { channel: "MAYORISTA", operationType: "DESPACHO", records: [turkey] };
  for (const changes of [
    { records: [{ ...turkey, typeCode: "PV" }] },
    { records: [{ ...turkey, priceKg: null, amount: null }] },
    { operationType: "DEVOLUCION" },
    { sourceModule: "MODULO_RECEPCION_POLLO_VIVO" },
    { sourceModule: "MODULO_DESPACHO_MAYORISTA_2" },
    { channel: "MINORISTA" }
  ]) {
    const html = buildWeightControlTicketHtml({ ...ticket, ...changes });
    assert.doesNotMatch(html, /PRECIO\/KG PAVO|TOTAL PAVO/);
  }
});

test("el ticket de Mayorista 2 reimprime lectura, merma y pesos calculados sin alterar Mayorista 1", () => {
  const html = compactHtml(buildWeightControlTicketHtml({
    code: "M2-20260814-001",
    channel: "MAYORISTA",
    sourceModule: "MODULO_DESPACHO_MAYORISTA_2",
    operationType: "DESPACHO",
    destinationName: "Despacho sin proveedor",
    records: [
      {
        typeCode: "HA",
        birds: 10,
        birdsPerCage: 5,
        cages: 2,
        readWeight: 12,
        adjustment: {
          code: "HEMBRA_ABIERTA",
          name: "Hembra abierta",
          additional_grams: 250,
          total_weight_kg: 2.5
        },
        grossWeight: 14.5,
        tareWeight: 1,
        netWeight: 13.5
      }
    ]
  }, "2026-08-14T12:30:00-05:00"));

  assert.match(
    html,
    /<th style="width:12%">TIPO<\/th>.*<th style="width:18%">LECT<\/th><th style="width:17%">MERM<\/th>.*<th style="width:17%">TARA<\/th>/
  );
  assert.match(
    html,
    /<td>HA<\/td> <td class="number">5<\/td> <td class="number">2<\/td> <td class="number">12\.00<\/td> <td class="number">2\.50<\/td> <td class="number">14\.50<\/td> <td class="number">1\.00<\/td>/
  );
  assert.match(
    html,
    /<th>TIPO<\/th> <th>LECT<\/th><th>MERM<\/th><th>PB<\/th><th>TARA<\/th><th>PN<\/th>.*<td>HA<\/td> <td>12\.00<\/td> <td>2\.50<\/td> <td>14\.50<\/td> <td>1\.00<\/td> <td>13\.50<\/td>/
  );
  assert.doesNotMatch(html, /RESUMEN MONETARIO/);
});

test("Mayorista 2 agrega un resumen monetario separado cuando las pesadas tienen precio", () => {
  const html = compactHtml(buildWeightControlTicketHtml({
    code: "M2-20260815-001",
    channel: "MAYORISTA",
    sourceModule: "MODULO_DESPACHO_MAYORISTA_2",
    operationType: "DESPACHO",
    destinationName: "Cliente gallinas",
    totalAmount: 140.55,
    records: [
      {
        typeCode: "GR",
        birds: 10,
        birdsPerCage: 5,
        cages: 2,
        readWeight: 12,
        adjustment: { total_weight_kg: 1 },
        grossWeight: 13,
        tareWeight: 2,
        netWeight: 11,
        priceKg: 10.05,
        amount: 110.55
      },
      {
        typeCode: "OT",
        birds: 0,
        birdsPerCage: 0,
        cages: 0,
        readWeight: 3,
        grossWeight: 3,
        tareWeight: 0,
        netWeight: 3,
        priceKg: 10,
        amount: 30
      }
    ]
  }, "2026-08-15T12:30:00-05:00"));

  assert.match(
    html,
    /RESUMEN MONETARIO.*<td>GR<\/td> <td>11\.00<\/td> <td>S\/ 10\.05<\/td> <td>S\/ 110\.55<\/td>.*<td>OT<\/td> <td>3\.00<\/td> <td>S\/ 10\.00<\/td> <td>S\/ 30\.00<\/td>/
  );
  assert.match(html, /TOTAL TICKET<\/span> <span>S\/ 140\.55<\/span>/);
  assert.match(html, /<th>LECT<\/th><th>MERM<\/th><th>PB<\/th><th>TARA<\/th><th>PN<\/th>/);
});

test("Mayorista 2 rechaza defensivamente una gallina u Otros sin precio", () => {
  assert.throws(() => buildWeightControlTicketHtml({
    code: "M2-20260815-002",
    channel: "MAYORISTA",
    sourceModule: "MODULO_DESPACHO_MAYORISTA_2",
    operationType: "DESPACHO",
    records: [{
      typeCode: "GALLINA_DOBLE",
      readWeight: 8,
      grossWeight: 8.5,
      tareWeight: 1,
      netWeight: 7.5,
      priceKg: null,
      amount: null
    }]
  }), /Falta asignar precio para: GALLINA_DOBLE/);
});

test("el título predeterminado se conserva exacto en tickets mayoristas y minoristas", () => {
  const expectedTitle = "DISTRIBUIDORA DIEGO ALBERTO";
  const wholesaleHtml = compactHtml(buildWeightControlTicketHtml({
    code: "T-TITULO-DEFAULT",
    operationType: "DESPACHO",
    destinationName: "Cliente mayorista",
    records: []
  }, "2026-08-15T12:30:00-05:00"));
  const retailHtml = compactHtml(buildWeightControlTicketHtml({
    code: "M-TITULO-DEFAULT",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    operatingDate: "2026-08-15",
    destinationName: "Cliente minorista",
    records: []
  }, "2026-08-15T12:30:00-05:00"));

  assert.match(wholesaleHtml, new RegExp(`<h1 class="business-name">${expectedTitle}</h1>`));
  assert.match(retailHtml, new RegExp(`<h1 class="business-name">${expectedTitle}</h1>`));
});

test("el título personalizado se conserva y se escapa en tickets mayoristas y minoristas", () => {
  const ticketTitle = 'Pollos <Norte> & "Sur" \'Uno\'';
  const escapedTitle = "Pollos &lt;Norte&gt; &amp; &quot;Sur&quot; &#39;Uno&#39;";
  const wholesaleHtml = compactHtml(buildWeightControlTicketHtml({
    code: "T-TITULO-PERSONALIZADO",
    operationType: "DESPACHO",
    destinationName: "Cliente mayorista",
    ticketTitle: `  ${ticketTitle}  `,
    records: []
  }, "2026-08-15T12:30:00-05:00"));
  const retailData = buildRetailTicketPrintData({
    code: "M-TITULO-PERSONALIZADO",
    channel: "MINORISTA",
    operation_type: "DESPACHO",
    operating_date: "2026-08-15",
    customer_label: "Venta publico",
    totals: { amount: 0 },
    weighings: []
  }, "", `  ${ticketTitle}  `);
  const retailHtml = compactHtml(buildWeightControlTicketHtml(
    retailData,
    "2026-08-15T12:30:00-05:00"
  ));

  assert.equal(retailData.ticketTitle, ticketTitle);
  assert.match(wholesaleHtml, new RegExp(`<h1 class="business-name">${escapedTitle}</h1>`));
  assert.match(retailHtml, new RegExp(`<h1 class="business-name">${escapedTitle}</h1>`));
  assert.doesNotMatch(wholesaleHtml, /<Norte>/);
  assert.doesNotMatch(retailHtml, /<Norte>/);
});

test("el mensaje global aparece pequeño, escapado y antes de los campos finales en ambos tickets", () => {
  const message = '  Gracias <cliente> & vuelva "pronto"  ';
  const expectedMessage = 'Gracias &lt;cliente&gt; &amp; vuelva &quot;pronto&quot;';
  const wholesaleHtml = compactHtml(buildWeightControlTicketHtml({
    code: "T-20260723-010",
    operationType: "DESPACHO",
    destinationName: "Cliente mayorista",
    ticketMessage: message,
    records: []
  }, "2026-07-23T12:30:00-05:00"));
  const retailData = buildRetailTicketPrintData({
    code: "M-20260723-010",
    channel: "MINORISTA",
    operation_type: "DESPACHO",
    operating_date: "2026-07-23",
    customer_label: "Venta público",
    ticket_message: message,
    totals: { amount: 0 },
    weighings: []
  });
  const retailHtml = compactHtml(buildWeightControlTicketHtml(
    retailData,
    "2026-07-23T12:30:00-05:00"
  ));

  assert.equal(retailData.ticketMessage, message.trim());
  assert.match(wholesaleHtml, new RegExp(`<p class="ticket-message">${expectedMessage}</p>.*OBSERV:.*NOMBRE:.*FIRMA:`));
  assert.match(retailHtml, new RegExp(`<p class="ticket-message">${expectedMessage}</p>.*OBSERV:.*NOMBRE:.*FIRMA:`));
  assert.match(wholesaleHtml, /\.ticket-message \{[^}]*font-size: 14px;/);
  assert.match(retailHtml, /\.ticket-message \{[^}]*font-size: 12\.5px;/);
  assert.doesNotMatch(wholesaleHtml, /<cliente>/);
  assert.doesNotMatch(retailHtml, /<cliente>/);
});

test("el bloque del mensaje no se imprime cuando la configuración está vacía", () => {
  const wholesaleHtml = buildWeightControlTicketHtml({
    code: "T-20260723-011",
    operationType: "DESPACHO",
    destinationName: "Cliente mayorista",
    ticketMessage: "   ",
    records: []
  }, "2026-07-23T12:30:00-05:00");
  const retailHtml = buildWeightControlTicketHtml({
    code: "M-20260723-011",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    operatingDate: "2026-07-23",
    destinationName: "Venta público",
    ticketMessage: null,
    records: []
  }, "2026-07-23T12:30:00-05:00");

  assert.doesNotMatch(wholesaleHtml, /<p class="ticket-message">/);
  assert.doesNotMatch(retailHtml, /<p class="ticket-message">/);
});

test("el ticket minorista reproduce el encabezado, detalle y resumen del control de peso", () => {
  const html = buildWeightControlTicketHtml({
    code: "231271",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    operatingDate: "2026-07-23",
    destinationName: "Edwin",
    totalAmount: 1703.19,
    delivery: {
      vehicle: {
        id: 30,
        plate: "MIN-001"
      },
      driver: {
        id: 40,
        name: "Chofer minorista"
      }
    },
    records: [
      {
        typeCode: "PB",
        birds: 40,
        birdsPerCage: 8,
        cages: 5,
        readWeight: 120.45,
        grossWeight: 120.45,
        tareWeight: 12.5,
        netWeight: 107.95,
        priceKg: 8.75,
        amount: 944.56
      },
      {
        typeCode: "PB",
        birds: 32,
        birdsPerCage: 8,
        cages: 4,
        readWeight: 96.7,
        grossWeight: 96.7,
        tareWeight: 10,
        netWeight: 86.7,
        priceKg: 8.75,
        amount: 758.63
      }
    ]
  }, "2026-07-24T12:30:00-05:00");
  const compact = compactHtml(html);

  assert.match(html, /<body class="retail-ticket">/);
  assert.doesNotMatch(html, /<body class="wholesale-ticket">/);
  assert.match(html, /body \{[^}]*width: 70mm;[^}]*font-size: 15px;/);
  assert.match(html, /\.business-name \{[^}]*font-size: 22px;/);
  assert.match(html, /\.detail-table th \{[^}]*font-size: 11\.5px;/);
  assert.match(html, /\.detail-table td \{[^}]*font-size: 14\.5px;/);
  assert.match(html, /\.retail-summary-table td \{[^}]*font-size: 13\.5px;/);
  assert.match(html, /\.form-fields \{[^}]*font-size: 16px;/);
  assert.match(compact, /<header class="center ticket-header"> <img class="ticket-logo" src="[^"]*\/images\/logo-avicola-negro\.png"[^>]*> <h1 class="business-name">DISTRIBUIDORA DIEGO ALBERTO<\/h1> <\/header>/);
  assert.match(
    compact,
    /CONTROL DE PESO<\/span> <span>231271<\/span>.*FECHA 23\/07\/2026.*EDWIN/
  );
  assert.match(compact, /CAMIÓN: MIN-001.*CHOFER: Chofer minorista/);
  assert.match(
    compact,
    /<th>TIPO<\/th> <th>C\/A<\/th> <th>C\.J<\/th> <th>PESO<br>BRUTO<\/th> <th>PESO<br>TARA<\/th> <th>CONTROL<br>PESO<\/th>/
  );
  assert.match(
    compact,
    /<td>PB<\/td> <td class="number">40<\/td> <td class="number">5<\/td> <td class="number">120\.45<\/td> <td class="number">12\.50<\/td>/
  );
  assert.match(
    compact,
    /<td>PB<\/td> <td class="number">32<\/td> <td class="number">4<\/td> <td class="number">96\.70<\/td> <td class="number">10\.00<\/td>/
  );
  assert.match(
    compact,
    /<tr><th>PESO<\/th><th>AVES<\/th><th>MERM<\/th><\/tr>.*<td>194\.65<\/td> <td>72<\/td> <td>0\.00<\/td>/
  );
  assert.match(
    compact,
    /<tr><th>P\.NETO<\/th><th>PRE\.<\/th><th>SOLES<\/th><\/tr>.*<td>194\.65<\/td> <td class="">8\.75<\/td> <td>1,703\.19<\/td>/
  );
  assert.doesNotMatch(html, /S\/\s/);
  assert.doesNotMatch(html, /12:30/);
});

test("el ticket minorista separa peso leido, tara, merma y peso neto cobrado", () => {
  const html = compactHtml(buildWeightControlTicketHtml({
    code: "T-20260723-004",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    operatingDate: "2026-07-23",
    destinationName: "Venta minorista",
    records: [
      {
        typeCode: "PP",
        birds: 10,
        birdsPerCage: 5,
        cages: 2,
        readWeight: 12,
        grossWeight: 14.5,
        tareWeight: 1,
        netWeight: 13.5,
        priceKg: 8.5,
        amount: 114.75
      }
    ]
  }, "2026-07-23T12:30:00-05:00"));

  assert.match(
    html,
    /<td>PP<\/td> <td class="number">10<\/td> <td class="number">2<\/td> <td class="number">12\.00<\/td> <td class="number">1\.00<\/td>/
  );
  assert.match(
    html,
    /<tr><th>PESO<\/th><th>AVES<\/th><th>MERM<\/th><\/tr>.*<td>11\.00<\/td> <td>10<\/td> <td>2\.50<\/td>/
  );
  assert.match(
    html,
    /<tr><th>P\.NETO<\/th><th>PRE\.<\/th><th>SOLES<\/th><\/tr>.*<td>13\.50<\/td> <td class="">8\.50<\/td> <td>114\.75<\/td>/
  );
});

test("la impresion minorista usa el precio manual congelado y no el precio vigente del cliente", () => {
  const apiTicket = {
    code: "M-20260724-001",
    channel: "MINORISTA",
    operation_type: "DESPACHO",
    operating_date: "2026-07-24",
    registered_at: "2026-07-24T10:30:00-05:00",
    client: {
      id: 15,
      name: "Cliente con tarifa propia",
      prices: {
        POLLO_PELADO: {
          price_kg: 8.5,
          source: "CLIENTE"
        }
      }
    },
    prices: {
      POLLO_PELADO: {
        price_kg: 10.25,
        source: "MANUAL",
        history_id: 30
      }
    },
    totals: {
      amount: 71.75
    },
    weighings: [
      {
        chicken_type_code: "POLLO_PELADO",
        birds: 10,
        birds_per_tray: 5,
        tray_count: 2,
        read_weight_kg: 12,
        gross_weight_kg: 12,
        tare_weight_kg: 5,
        net_weight_kg: 7,
        price_kg: 10.25,
        price_origin: "MANUAL",
        amount: 71.75
      }
    ]
  };
  const printData = buildRetailTicketPrintData(apiTicket);
  const html = compactHtml(buildWeightControlTicketHtml(printData, apiTicket.registered_at));

  assert.equal(printData.records[0].priceKg, 10.25);
  assert.equal(printData.records[0].amount, 71.75);
  assert.match(
    html,
    /<tr><th>P\.NETO<\/th><th>PRE\.<\/th><th>SOLES<\/th><\/tr>.*<td>7\.00<\/td> <td class="">10\.25<\/td> <td>71\.75<\/td>/
  );
  assert.doesNotMatch(html, /<td class="">8\.50<\/td>/);
});

test("la venta pública de Minorista 2 queda identificada en la impresión", () => {
  const apiTicket = {
    code: "M-20260724-002",
    channel: "MINORISTA",
    operation_type: "DESPACHO",
    operating_date: "2026-07-24",
    registered_at: "2026-07-24T10:35:00-05:00",
    customer_type: "VENTA_PUBLICO",
    customer_label: "Venta público",
    client: null,
    totals: {
      amount: 80
    },
    weighings: [{
      chicken_type_code: "POLLO_PELADO",
      birds: 5,
      birds_per_tray: 5,
      tray_count: 1,
      read_weight_kg: 12.5,
      gross_weight_kg: 12.5,
      tare_weight_kg: 2.5,
      net_weight_kg: 10,
      price_kg: 8,
      price_origin: "GENERAL",
      amount: 80
    }]
  };

  const printData = buildRetailTicketPrintData(apiTicket);
  const html = compactHtml(buildWeightControlTicketHtml(printData, apiTicket.registered_at));

  assert.equal(printData.destinationName, "Venta público");
  assert.equal(printData.customerKind, "VENTA_PUBLICO");
  assert.match(html, /VENTA PÚBLICO/);
});

test("el ticket minorista conserva pollos reales y bandejas incluso cuando son cero", () => {
  const html = compactHtml(buildWeightControlTicketHtml({
    code: "T-20260723-005",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    destinationName: "Venta minorista",
    records: [
      {
        typeCode: "PP",
        birds: 5,
        birdsPerCage: 5,
        cages: 0,
        readWeight: 11.25,
        grossWeight: 11.25,
        tareWeight: 0,
        netWeight: 11.25,
        priceKg: 8,
        amount: 90
      }
    ]
  }, "2026-07-23T12:30:00-05:00"));

  assert.match(
    html,
    /<td>PP<\/td> <td class="number">5<\/td> <td class="number">0<\/td> <td class="number">11\.25<\/td>/
  );
});

test("el retiro directo minorista no imprime un transporte inexistente", () => {
  const html = buildWeightControlTicketHtml({
    code: "T-20260723-006",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    operatingDate: "2026-07-23",
    destinationName: "Cliente que retira",
    delivery: {
      mode: "CUSTOMER_PICKUP",
      vehicle: null,
      driver: null
    },
    records: []
  }, "2026-07-23T12:30:00-05:00");

  assert.doesNotMatch(html, /TRANSPORTE:/);
  assert.doesNotMatch(html, /RETIRO DIRECTO/);
  assert.doesNotMatch(html, /CAMIÓN:/);
  assert.doesNotMatch(html, /CHOFER:/);
  assert.doesNotMatch(html, /<section class="delivery">/);
});

test("el ticket minorista muestra VARIOS cuando las pesadas tienen precios diferentes", () => {
  const html = compactHtml(buildWeightControlTicketHtml({
    code: "T-20260723-007",
    channel: "MINORISTA",
    operationType: "DESPACHO",
    operatingDate: "2026-07-23",
    destinationName: "Venta con precios mixtos",
    totalAmount: 233,
    records: [
      {
        typeCode: "PP",
        birds: 10,
        cages: 2,
        readWeight: 16,
        grossWeight: 16,
        tareWeight: 1,
        netWeight: 15,
        priceKg: 8,
        amount: 120
      },
      {
        typeCode: "PB",
        birds: 8,
        cages: 2,
        readWeight: 14,
        grossWeight: 14,
        tareWeight: 1.5,
        netWeight: 12.5,
        priceKg: 9,
        amount: 112.5
      }
    ]
  }, "2026-07-23T12:30:00-05:00"));

  assert.match(
    html,
    /<tr><th>P\.NETO<\/th><th>PRE\.<\/th><th>SOLES<\/th><\/tr>.*<td>27\.50<\/td> <td class="price-various">VARIOS<\/td> <td>233\.00<\/td>/
  );
});

test("el bloque de transporte mayorista se omite cuando el despacho no lo requiere", () => {
  const html = buildWeightControlTicketHtml({
    code: "T-20260723-002",
    operationType: "DESPACHO",
    destinationName: "Almacén interno",
    records: []
  }, "2026-07-23T12:30:00-05:00");

  assert.doesNotMatch(html, /CAMIÓN:/);
  assert.doesNotMatch(html, /CHOFER:/);
  assert.doesNotMatch(html, /<section class="delivery">/);
});

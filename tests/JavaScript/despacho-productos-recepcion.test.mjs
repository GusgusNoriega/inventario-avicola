import assert from "node:assert/strict";
import test from "node:test";
import { bindReceptionPager } from "../../public/js/product-dispatch-reception-pager.js";
import {
  buildProductReceptionStickerHtml,
  previewProductReceptionSticker,
  printProductReceptionSticker,
  receptionStickerSettings
} from "../../public/js/product-dispatch-reception-printer.js";

const ticket = { product_name: "Pollo & alas", weight_kg: "2.350", barcode_value: "9900000000011" };

test("la etiqueta sin configurar conserva sus medidas y valida el EAN-13", () => {
  const html = buildProductReceptionStickerHtml(ticket);
  assert.match(html, /@page { size: 50mm 50mm; margin: 0;/);
  assert.match(html, /grid-template-rows: 18mm 8\.5mm 20\.7mm/);
  assert.match(html, /product-reception-sticker-logo\.png/);
  assert.doesNotMatch(html, /<strong class="sticker-name"/);
  assert.throws(() => buildProductReceptionStickerHtml({ ...ticket, barcode_value: "9900000000012" }), /validación/);
});

test("el nombre se imprime como texto y los cambios de altura mantienen el ancho y las barras", () => {
  const settings = { name: '  Avícola <Sur> & "Sol"  ', logo_height_mm: 22.5, barcode_height_mm: 12 };
  const html = buildProductReceptionStickerHtml(ticket, settings);
  assert.match(html, /<strong class="sticker-name">Avícola &lt;Sur&gt; &amp; &quot;Sol&quot;<\/strong>/);
  assert.match(html, /Pollo &amp; alas/);
  assert.match(html, /2,35<small>kg<\/small>/);
  assert.match(html, /grid-template-rows: 22\.5mm 8\.5mm 12mm/);
  assert.match(html, /\.barcode {[^}]*width: 34mm; height: 100%/);
  assert.match(html, /preserveAspectRatio="none"/);
  const svg = source => source.match(/<svg .*?<\/svg>/)[0];
  assert.equal(svg(html), svg(buildProductReceptionStickerHtml(ticket)));
  assert.doesNotMatch(buildProductReceptionStickerHtml(ticket, { ...settings, name: "  " }), /<strong/);
});

test("se respeta la altura elegida y se reduce la otra solo cuando hace falta espacio", () => {
  const defaults = receptionStickerSettings();
  assert.deepEqual(receptionStickerSettings({ ...defaults, barcode_height_mm: 30.7 }, "barcode_height_mm"),
    { name: "", logo_height_mm: 8, barcode_height_mm: 30.7 });
  assert.deepEqual(receptionStickerSettings({ ...defaults, logo_height_mm: 28.7 }, "logo_height_mm"),
    { name: "", logo_height_mm: 28.7, barcode_height_mm: 10 });
  const small = { name: "Sur", logo_height_mm: 12.3, barcode_height_mm: 15.6 };
  assert.deepEqual(receptionStickerSettings(small), small);
  assert.deepEqual(receptionStickerSettings({ logo_height_mm: NaN, barcode_height_mm: "10; color:red" }), defaults);
});

test("la vista previa utiliza el contenido de impresión y ajusta el nombre al alto del logo", () => {
  const settings = { name: "Avícola San José", logo_height_mm: 8, barcode_height_mm: 20 };
  const name = {
    style: {},
    clientWidth: 120,
    scrollWidth: 120,
    parentElement: { getBoundingClientRect: () => ({ height: 30 }) },
    getBoundingClientRect() { return { height: (parseFloat(this.style.fontSize) || 18) * 2 }; }
  };
  const shadowRoot = { querySelector: () => name };
  previewProductReceptionSticker({ shadowRoot }, ticket, settings);
  assert.ok(buildProductReceptionStickerHtml(ticket, settings).includes(shadowRoot.innerHTML));
  assert.equal(name.style.fontSize, "15px");
});

test("la impresión usa los ajustes guardados y reduce la letra antes de partir una palabra", t => {
  const name = {
    style: {},
    clientWidth: 100,
    get scrollWidth() { return 8 * parseFloat(this.style.fontSize); },
    parentElement: { getBoundingClientRect: () => ({ height: 60 }) },
    getBoundingClientRect: () => ({ height: 24 })
  };
  const print = t.mock.fn();
  const frame = {
    setAttribute() {},
    addEventListener(type, callback) { this.load = callback; },
    contentWindow: {
      document: { querySelector: selector => selector === ".sticker-name" ? name : null },
      addEventListener() {},
      focus() {},
      print
    }
  };
  const originalDocument = globalThis.document;
  const originalWindow = globalThis.window;
  t.after(() => {
    globalThis.document = originalDocument;
    globalThis.window = originalWindow;
  });
  globalThis.document = { createElement: () => frame, body: { appendChild() {} } };
  globalThis.window = { setTimeout(callback, delay) { if (delay === 150) callback(); } };

  const settings = { name: "Distribuidora", logo_height_mm: 19, barcode_height_mm: 17 };
  printProductReceptionSticker(ticket, { settings });
  frame.load();
  assert.equal(frame.srcdoc, buildProductReceptionStickerHtml(ticket, settings));
  assert.equal(name.style.fontSize, "12px");
  assert.equal(name.style.overflowWrap, "normal");
  assert.equal(print.mock.callCount(), 1);
});

function fixture(t, { height = 368, row = 68, columns = 1 } = {}) {
  const grid = {
    id: "prHistoryList",
    clientHeight: height,
    getBoundingClientRect() { return { height: this.clientHeight }; }
  };
  const previous = new EventTarget();
  const next = new EventTarget();
  const range = {};
  const controls = {
    querySelectorAll: selector => selector === "button" && [previous, next],
    querySelector: selector => selector === ".pr-page-range" && range
  };
  const mocks = {
    document: { getElementById: id => id === "prHistoryListPages" && controls },
    getComputedStyle: () => ({
      gridTemplateColumns: Array(columns).fill("200px").join(" "),
      gridAutoRows: `${row}px`,
      rowGap: "7px"
    }),
    requestAnimationFrame: callback => callback(),
    ResizeObserver: class {
      constructor(callback) { this.callback = callback; }
      observe(element) { element.resize = this.callback; }
    }
  };
  for (const [name, mock] of Object.entries(mocks)) {
    const original = globalThis[name];
    globalThis[name] = mock;
    t.after(() => {
      if (original === undefined) delete globalThis[name];
      else globalThis[name] = original;
    });
  }
  const render = bindReceptionPager(grid, id => `[${id}]`);
  return { grid, render, range, controls, previous, next };
}

test("el historial muestra solo filas completas y desactiva la navegación en los extremos", t => {
  const { render, grid, range, controls, previous, next } = fixture(t);
  render([1, 2, 3, 4, 5, 6, 7]);
  assert.equal(grid.innerHTML, "[1][2][3][4][5]");
  assert.equal(controls.hidden, false);
  assert.equal(previous.disabled, true);
  assert.equal(next.disabled, false);
  next.dispatchEvent(new Event("click"));
  assert.equal(grid.innerHTML, "[6][7]");
  assert.equal(range.textContent, "6–7 de 7");
  assert.equal(previous.disabled, false);
  assert.equal(next.disabled, true);
  previous.dispatchEvent(new Event("click"));
  assert.equal(range.textContent, "1–5 de 7");
});

test("al pasar de cinco a seis filas y volver, el historial conserva el ticket de referencia", t => {
  const { grid, render, next, range } = fixture(t);
  render(Array.from({ length: 20 }, (_, i) => i + 1));
  next.dispatchEvent(new Event("click"));
  assert.equal(range.textContent, "6–10 de 20");
  grid.clientHeight = 443;
  grid.resize();
  assert.equal(range.textContent, "1–6 de 20");
  grid.clientHeight = 368;
  grid.resize();
  assert.equal(range.textContent, "6–10 de 20");
});

test("los accesos rápidos de dos columnas conservan la página al seleccionar y vuelven al inicio al filtrar", t => {
  const { render, grid, next, controls } = fixture(t, { height: 160, row: 52, columns: 2 });
  const products = [1, 2, 3, 4, 5, 6, 7];
  render(products);
  assert.equal(grid.innerHTML, "[1][2][3][4]");
  next.dispatchEvent(new Event("click"));
  render(products, "", { reset: false });
  assert.equal(grid.innerHTML, "[5][6][7]");
  render(products.slice(1));
  assert.equal(grid.innerHTML, "[2][3][4][5]");
  render(products.slice(3));
  assert.equal(controls.hidden, true);
});

test("una búsqueda vacía oculta los botones y conserva su aviso al redimensionar", t => {
  const { render, grid, controls } = fixture(t);
  render([1, 2, 3, 4, 5, 6]);
  render([], "<p>Sin resultados</p>");
  grid.clientHeight = 443;
  grid.resize();
  assert.equal(grid.innerHTML, "<p>Sin resultados</p>");
  assert.equal(controls.hidden, true);
});

import assert from "node:assert/strict";
import test from "node:test";
import { bindReceptionPager } from "../../public/js/product-dispatch-reception-pager.js";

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

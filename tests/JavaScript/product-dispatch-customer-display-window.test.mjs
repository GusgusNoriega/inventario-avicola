import assert from "node:assert/strict";
import test from "node:test";
import { createProductCustomerDisplayWindowPlacement } from "../../public/js/product-dispatch-customer-display-window.js";

const secondary = { availLeft: -1920, availTop: 0, availWidth: 1920, availHeight: 1040, left: -1920, top: -40 };

function harness() {
  const calls = [];
  const timers = new Map();
  let sequence = 0;
  let manager;
  const document = {
    fullscreenElement: null,
    async exitFullscreen() {
      calls.push(["exit"]);
      document.fullscreenElement = null;
      manager.restore();
    },
    documentElement: {
      async requestFullscreen(options) {
        calls.push(["fullscreen", options]);
        document.fullscreenElement = document.documentElement;
        manager.restore();
      }
    }
  };
  const window = {
    screenX: 2050, screenY: 40, outerWidth: 1200, outerHeight: 800,
    moveTo: (...args) => calls.push(["move", ...args]),
    resizeTo: (...args) => calls.push(["resize", ...args]),
    focus() { assert.fail("La recuperación no debe quitar el foco al vendedor"); },
    setTimeout(callback) { timers.set(++sequence, callback); return sequence; },
    clearTimeout(id) { timers.delete(id); }
  };
  manager = createProductCustomerDisplayWindowPlacement({ window, document });
  return {
    calls, timers, window, document, manager,
    runTimers() {
      for (const [id, callback] of [...timers]) { timers.delete(id); callback(); }
    }
  };
}

test("fija el segundo monitor antes de pantalla completa, respetando coordenadas negativas y cero", async () => {
  const h = harness();
  await h.manager.fullscreenOnScreen(secondary);
  assert.deepEqual(h.calls, [
    ["move", -1920, 0], ["resize", 1920, 1040],
    ["fullscreen", { navigationUI: "hide", screen: secondary }]
  ]);
  assert.equal(h.timers.size, 0);
});

test("recupera el monitor al perder pantalla completa por impresión sin volver a solicitarla", async () => {
  const h = harness();
  await h.manager.fullscreenOnScreen(secondary);
  h.calls.length = 0;
  h.document.fullscreenElement = null;
  h.manager.restore();
  h.manager.restore();
  assert.equal(h.timers.size, 1);
  h.runTimers();
  assert.deepEqual(h.calls, [["move", -1920, 0], ["resize", 1920, 1040]]);
});

test("cambiar de monitor no ejecuta una restauración pendiente hacia el monitor anterior", async () => {
  const h = harness();
  await h.manager.fullscreenOnScreen(secondary);
  h.calls.length = 0;
  const next = { availLeft: 1920, availTop: 0, availWidth: 1600, availHeight: 900 };
  await h.manager.fullscreenOnScreen(next);
  h.runTimers();
  assert.deepEqual(h.calls, [
    ["exit"], ["move", 1920, 0], ["resize", 1600, 900],
    ["fullscreen", { navigationUI: "hide", screen: next }]
  ]);
});

test("mantiene el respaldo de pantalla completa cuando el navegador no admite la opción screen", async () => {
  const h = harness();
  h.document.documentElement.requestFullscreen = async (options) => {
    h.calls.push(["fullscreen", options]);
    if (options.screen) throw new Error("screen no admitido");
    h.document.fullscreenElement = h.document.documentElement;
  };
  await h.manager.fullscreenOnScreen(secondary);
  assert.deepEqual(h.calls.slice(-2), [
    ["fullscreen", { navigationUI: "hide", screen: secondary }],
    ["fullscreen", { navigationUI: "hide" }]
  ]);
});

test("conserva la posición elegida arrastrando la ventana y respeta la salida manual de pantalla completa", () => {
  const h = harness();
  h.manager.rememberCurrentWindow();
  h.manager.restore();
  h.runTimers();
  assert.deepEqual(h.calls, [["move", 2050, 40], ["resize", 1200, 800]]);
});

test("no mueve ventanas sin ubicación guardada, durante pantalla completa ni después de salir de la página", async () => {
  const h = harness();
  h.manager.restore();
  assert.equal(h.timers.size, 0);
  await h.manager.fullscreenOnScreen(secondary);
  h.calls.length = 0;
  h.manager.restore();
  h.runTimers();
  assert.deepEqual(h.calls, []);
  h.document.fullscreenElement = null;
  h.manager.restore();
  h.manager.cancelRestore();
  h.runTimers();
  assert.deepEqual(h.calls, []);
});

test("si el navegador restringe movimiento y tamaño todavía intenta pantalla completa", async () => {
  const h = harness();
  h.window.moveTo = h.window.resizeTo = () => { throw new Error("Restringido"); };
  await h.manager.fullscreenOnScreen(secondary);
  assert.ok(h.document.fullscreenElement);
  h.document.fullscreenElement = null;
  h.manager.restore();
  assert.doesNotThrow(() => h.runTimers());
});

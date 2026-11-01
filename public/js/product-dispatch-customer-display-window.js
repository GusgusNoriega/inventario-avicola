function finiteNumber(value, fallback) {
  return value !== null && value !== undefined && Number.isFinite(Number(value))
    ? Number(value)
    : fallback;
}

export function createProductCustomerDisplayWindowPlacement({ window, document }) {
  let placement = null;
  let changingScreen = false;
  let restoreTimer = null;

  function cancelRestore() {
    if (restoreTimer !== null) window.clearTimeout(restoreTimer);
    restoreTimer = null;
  }

  function placeWindow() {
    if (!placement || document.fullscreenElement) return;
    // No se enfoca la ventana: el vendedor debe conservar el diálogo de impresión.
    try { window.moveTo(placement.left, placement.top); } catch { /* El navegador puede restringir el movimiento. */ }
    try { window.resizeTo(placement.width, placement.height); } catch { /* Se conserva la posición si no permite redimensionar. */ }
  }

  function restore() {
    cancelRestore();
    if (changingScreen || document.fullscreenElement || !placement) return;
    // Espera a que el navegador termine de restaurar los límites de la ventana.
    restoreTimer = window.setTimeout(() => {
      restoreTimer = null;
      if (!changingScreen) placeWindow();
    }, 150);
  }

  function rememberCurrentWindow() {
    cancelRestore();
    placement = {
      left: finiteNumber(window.screenX, 0),
      top: finiteNumber(window.screenY, 0),
      width: Math.max(1, finiteNumber(window.outerWidth, 1366)),
      height: Math.max(1, finiteNumber(window.outerHeight, 768))
    };
  }

  async function fullscreenOnScreen(screen) {
    cancelRestore();
    changingScreen = true;
    try {
      if (document.fullscreenElement) await document.exitFullscreen();
      placement = {
        left: finiteNumber(screen.availLeft, finiteNumber(screen.left, 0)),
        top: finiteNumber(screen.availTop, finiteNumber(screen.top, 0)),
        width: Math.max(1, finiteNumber(screen.availWidth, finiteNumber(screen.width, 1366))),
        height: Math.max(1, finiteNumber(screen.availHeight, finiteNumber(screen.height, 768)))
      };
      // Fija también la ubicación normal, no solo el monitor de pantalla completa.
      placeWindow();
      try {
        await document.documentElement.requestFullscreen({ navigationUI: "hide", screen });
      } catch {
        await document.documentElement.requestFullscreen({ navigationUI: "hide" });
      }
    } finally {
      changingScreen = false;
    }
  }

  return { fullscreenOnScreen, rememberCurrentWindow, restore, cancelRestore };
}

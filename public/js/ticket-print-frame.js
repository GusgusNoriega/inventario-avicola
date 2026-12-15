import { prepareTicketLogo } from "./ticket-logo.js";

export function printTicketHtml(html, title, options) {
  const frame = document.createElement("iframe");
  let cleanupTimer = null;
  let cleanedUp = false;

  frame.className = "ticket-print-frame";
  frame.title = title;
  frame.setAttribute("aria-hidden", "true");
  frame.addEventListener("load", async () => {
    const printWindow = frame.contentWindow;
    if (!printWindow) {
      frame.remove();
      options.onError?.(new Error("No se pudo preparar el ticket para imprimir."));
      return;
    }

    try {
      const logo = printWindow.document?.querySelector(".ticket-logo");
      if (logo) {
        if (typeof options.prepareLogo === "function") {
          await options.prepareLogo(logo);
        } else {
          await prepareTicketLogo(logo, options.logoView || null);
        }
      }
    } catch {
      frame.remove();
      options.onError?.(new Error("No se pudo cargar el logo del ticket. Vuelve a intentar la impresión."));
      return;
    }

    const cleanup = () => {
      if (cleanedUp) return;
      cleanedUp = true;
      if (cleanupTimer) window.clearTimeout(cleanupTimer);
      frame.remove();
      options.onAfterPrint?.();
    };

    printWindow.addEventListener("afterprint", cleanup, { once: true });
    cleanupTimer = window.setTimeout(cleanup, 60000);
    window.setTimeout(() => {
      try {
        options.onBeforePrint?.(printWindow.document);
        if (options.focus !== false) printWindow.focus();
        printWindow.print();
        options.onSuccess?.();
      } catch (error) {
        cleanup();
        options.onError?.(error);
      }
    }, 150);
  }, { once: true });

  frame.srcdoc = html;
  document.body.appendChild(frame);
  return true;
}

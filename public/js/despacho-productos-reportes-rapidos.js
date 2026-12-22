const find = (name) => document.getElementById(`quick${name}`);
const form = find("Filters");
const rows = [...document.querySelectorAll(".quick-client")];
const preview = find("Preview");
const viewer = find("Viewer");
const paper = find("Paper");
const download = find("Download");
const share = find("Share");
const status = find("Status");
const message = find("Message");
const open = find("Open");
const initial = new URLSearchParams(new FormData(form)).toString();
let selected;
let loading;
let version;
let pdfUrl;
let sharing = false;

function checkFilters() {
  const dirty = new URLSearchParams(new FormData(form)).toString() !== initial;
  find("Dirty").hidden = !dirty;
  find("Results").inert = dirty;
  form.elements.date_to.min = form.elements.date_from.value;
  const today = new URL(find("Today").href);
  today.searchParams.set("station", form.elements.station.value);
  find("Today").href = today;
}

function showMessage(text = "", error = false) {
  message.textContent = text;
  message.hidden = !text;
  message.classList.toggle("is-error", error);
}

function updateShare() {
  share.disabled = sharing || !version || !selected.dataset.phone || preview.dataset.enabled !== "1";
}

async function readError(response) {
  if ([401, 419].includes(response.status) || response.redirected) {
    return "La sesión venció. Vuelve a iniciar sesión.";
  }
  if (response.status === 429) return "Espera un minuto y vuelve a intentarlo.";
  if (response.status < 500) {
    const data = await response.json().catch(() => null);
    if (data?.message) return data.message;
  }
  return "No se pudo preparar el reporte. Vuelve a intentarlo.";
}

async function showPdf(blob, signal) {
  const [pdfjs, data] = await Promise.all([import("./pdfjs-5.7.284/pdf.min.js"), blob.arrayBuffer()]);
  if (signal.aborted) return;
  pdfjs.GlobalWorkerOptions.workerSrc = new URL("./pdfjs-5.7.284/pdf.worker.min.js", import.meta.url).href;
  const task = pdfjs.getDocument({ data, isEvalSupported: false });
  signal.addEventListener("abort", () => task.destroy(), { once: true });
  const pdf = await task.promise;
  if (signal.aborted) return;
  const prev = find("Prev");
  const next = find("Next");
  let current = 1;
  let zoom = 100;

  function resize(percent) {
    zoom = percent;
    paper.firstElementChild.style.width = zoom + "%";
    find("Fit").textContent = zoom + "%";
    find("Smaller").disabled = zoom <= 75;
    find("Larger").disabled = zoom >= 250;
  }

  async function draw(number) {
    prev.disabled = next.disabled = true;
    try {
      const page = await pdf.getPage(number);
      if (signal.aborted) return;
      const canvas = document.createElement("canvas");
      const viewport = page.getViewport({ scale: 2.5 });
      canvas.width = Math.ceil(viewport.width);
      canvas.height = Math.ceil(viewport.height);
      canvas.setAttribute("aria-label", `Página ${number} del reporte de ${find("Title").textContent}`);
      await page.render({ canvas, viewport }).promise;
      page.cleanup();
      if (signal.aborted) return;
      current = number;
      paper.replaceChildren(canvas);
      resize(zoom);
      paper.scrollTo(0, 0);
      find("Page").textContent = `${current} de ${pdf.numPages}`;
      prev.disabled = current === 1;
      next.disabled = current === pdf.numPages;
      viewer.hidden = false;
      status.hidden = true;
    } catch {
      if (!signal.aborted) previewError();
    }
  }

  prev.addEventListener("click", () => draw(current - 1), { signal });
  next.addEventListener("click", () => draw(current + 1), { signal });
  find("Fit").addEventListener("click", () => resize(100), { signal });
  find("Smaller").addEventListener("click", () => resize(zoom - 25), { signal });
  find("Larger").addEventListener("click", () => resize(zoom + 25), { signal });
  await draw(1);
}

function previewError() {
  viewer.hidden = true;
  status.hidden = false;
  status.textContent = "No se pudo mostrar la vista previa. Pulsa Descargar PDF para revisar el archivo.";
}

async function selectClient(row, scroll = false) {
  if (sharing) return;
  loading?.abort();
  loading = new AbortController();
  const { signal } = loading;
  selected = row;
  for (const item of rows) item.setAttribute("aria-pressed", String(item === row));
  find("Title").textContent = row.querySelector("strong").textContent;
  find("Recipient").textContent = row.dataset.phone ? `WhatsApp +${row.dataset.phone}` : "Sin teléfono de WhatsApp.";
  const edit = find("Edit");
  edit.hidden = Boolean(row.dataset.phone) || !row.dataset.edit;
  if (!edit.hidden) edit.href = row.dataset.edit;

  version = null;
  updateShare();
  showMessage();
  open.hidden = true;
  open.removeAttribute("href");
  download.setAttribute("aria-disabled", "true");
  download.removeAttribute("href");
  viewer.hidden = true;
  paper.replaceChildren();
  if (pdfUrl) URL.revokeObjectURL(pdfUrl);
  status.hidden = false;
  status.textContent = "Preparando el reporte…";
  if (scroll && window.matchMedia("(max-width: 900px)").matches) preview.scrollIntoView({ block: "start" });

  try {
    const url = new URL(row.dataset.pdf);
    url.searchParams.set("preview", "1");
    const response = await fetch(url, { signal, cache: "no-store", headers: { Accept: "application/json" } });
    if (!response.ok || !response.headers.get("Content-Type")?.includes("application/pdf")) {
      throw new Error(await readError(response));
    }
    const blob = await response.blob();
    if (signal.aborted) return;
    pdfUrl = URL.createObjectURL(blob);
    download.href = pdfUrl;
    download.download = response.headers.get("Content-Disposition")?.match(/filename="([^"]+)"/)?.[1] || "reporte-despacho.pdf";
    download.removeAttribute("aria-disabled");
    version = response.headers.get("X-Report-Version");
    updateShare();
    await showPdf(blob, signal).catch(() => { if (!signal.aborted) previewError(); });
  } catch (error) {
    if (!signal.aborted) status.textContent = error.message + " Selecciona el cliente para reintentar.";
  }
}

async function shareReport() {
  if (share.disabled || !version || find("Results").inert) return;
  // Abrir en el clic conserva el gesto del usuario en navegadores que bloquean ventanas emergentes.
  const popup = window.open("about:blank", "_blank");
  if (popup) popup.opener = null;
  sharing = true;
  updateShare();
  open.hidden = true;
  showMessage("Preparando el enlace de un solo uso…");
  try {
    const response = await fetch(selected.dataset.share, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]').content,
      },
      body: JSON.stringify({ version, expected_phone: selected.dataset.phone }),
    });
    if (!response.ok) throw new Error(await readError(response));
    const { url } = await response.json();
    if (popup && !popup.closed) {
      popup.location.replace(url);
      showMessage("Confirma el envío en WhatsApp Web.");
    } else {
      open.href = url;
      open.hidden = false;
      showMessage("Enlace listo. Abre WhatsApp Web para confirmar el envío.");
    }
  } catch (error) {
    popup?.close();
    showMessage(error.message, true);
  } finally {
    sharing = false;
    updateShare();
  }
}

form.addEventListener("input", checkFilters);
form.addEventListener("change", checkFilters);
window.addEventListener("pageshow", checkFilters);
for (const row of rows) row.addEventListener("click", () => selectClient(row, true));
share.addEventListener("click", shareReport);
if (rows.length) selectClient(rows[0]);

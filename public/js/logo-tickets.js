import { apiRequest } from "./api-client.js";
import { DEFAULT_LOGO, DEFAULT_WIDTH, LOGO_ENDPOINT, logoSource } from "./ticket-logo.js";

const form = document.getElementById("logoForm");
const controls = document.getElementById("logoControls");
const input = document.getElementById("logoFile");
const name = document.getElementById("logoName");
const width = document.getElementById("logoWidth");
const label = document.getElementById("widthLabel");
const image = document.getElementById("previewLogo");
const status = document.getElementById("logoStatus");
const save = document.getElementById("saveLogo");
const discard = document.getElementById("discardLogo");
const restore = document.getElementById("restoreLogo");
const viewInputs = [...form.querySelectorAll("[data-logo-view]")];
const apiEndpoint = form.dataset.apiEndpoint || LOGO_ENDPOINT;
let saved = null;
let upload = null;
let temporaryUrl = null;
let restoring = false;

function message(text, error = false) {
  status.textContent = text;
  status.classList.toggle("is-error", error);
}

function draftViews() {
  return Object.fromEntries(viewInputs.map((input) => [input.dataset.logoView, input.checked]));
}

function viewsChanged() {
  if (!saved) return false;
  const savedViews = saved.views || {};
  return viewInputs.some((input) => input.checked !== (savedViews[input.dataset.logoView] !== false));
}

async function loadSettings() {
  const { data } = await apiRequest(apiEndpoint, { signal: AbortSignal.timeout(10000) });
  if (!Number.isInteger(data?.width_mm)) throw new Error("No se pudo consultar la configuración del logo.");
  return data;
}

function updateControls(busy = false) {
  const logoChanged = saved && (upload || restoring || Number(width.value) !== saved.width_mm);
  const changed = saved && (logoChanged || viewsChanged());
  form.setAttribute("aria-busy", String(busy));
  controls.disabled = busy || !saved;
  save.disabled = busy || !changed;
  discard.disabled = busy || (saved && !changed);
  discard.textContent = saved ? "Descartar cambios" : "Volver a cargar";
  restore.disabled = !upload && (!saved?.png || restoring) && Number(width.value) === DEFAULT_WIDTH;
  label.textContent = `${width.value} mm`;
  image.style.width = `${width.value}mm`;
}

function resetDraft(original = false) {
  if (temporaryUrl) URL.revokeObjectURL(temporaryUrl);
  temporaryUrl = null;
  upload = null;
  input.value = "";
  restoring = original && Boolean(saved.png);
  width.value = original ? DEFAULT_WIDTH : saved.width_mm;
  const savedViews = saved.views || {};
  viewInputs.forEach((input) => {
    input.checked = savedViews[input.dataset.logoView] !== false;
  });
  image.src = original ? DEFAULT_LOGO : logoSource(saved);
  name.textContent = !original && saved.png ? "Logo personalizado" : "Logo original";
  updateControls();
}

async function load() {
  updateControls(true);
  message("Cargando configuración…");
  try {
    saved = await loadSettings();
    resetDraft();
    message("");
  } catch (error) {
    updateControls();
    message(error.message, true);
  }
}

input.addEventListener("change", async () => {
  const file = input.files[0];
  input.value = "";
  if (!file) return;
  if (file.type !== "image/png" || file.size > 2 * 1024 * 1024) {
    message("Selecciona un archivo PNG de hasta 2 MB.", true);
    return;
  }

  updateControls(true);
  const url = URL.createObjectURL(file);
  try {
    const candidate = new Image();
    candidate.src = url;
    await candidate.decode();
    if (candidate.naturalWidth > 3000 || candidate.naturalHeight > 3000) {
      throw new Error("La imagen supera los 3000 × 3000 píxeles.");
    }
    if (temporaryUrl) URL.revokeObjectURL(temporaryUrl);
    temporaryUrl = url;
    upload = file;
    restoring = false;
    image.src = url;
    name.textContent = file.name;
    message("Vista previa sin guardar.");
  } catch (error) {
    URL.revokeObjectURL(url);
    message(error instanceof DOMException ? "No se pudo abrir el PNG." : error.message, true);
  } finally {
    updateControls();
  }
});

width.addEventListener("input", () => {
  updateControls();
  message(save.disabled ? "" : "Vista previa sin guardar.");
});

viewInputs.forEach((input) => {
  input.addEventListener("change", () => {
    updateControls();
    message(save.disabled ? "" : "Preferencias de impresión sin guardar.");
  });
});

restore.addEventListener("click", () => {
  resetDraft(true);
  message(save.disabled ? "" : "Guarda los cambios para volver al logo original.");
});

discard.addEventListener("click", () => {
  if (!saved) return load();
  resetDraft();
  message("Cambios descartados.");
});

form.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (save.disabled) return;
  const logoChanged = Boolean(upload || restoring || Number(width.value) !== saved.width_mm);
  const visibilityOnly = !logoChanged;
  const body = new FormData();
  body.set("action", visibilityOnly ? "visibility" : upload ? "replace" : restoring ? "restore" : "resize");
  if (!visibilityOnly) body.set("width_mm", width.value);
  if (upload) body.set("logo", upload);
  Object.entries(draftViews()).forEach(([view, enabled]) => {
    body.set(`views[${view}]`, enabled ? "1" : "0");
  });
  updateControls(true);
  message("Guardando…");
  try {
    const response = await apiRequest(apiEndpoint, { method: "POST", body });
    saved = response.data;
    resetDraft();
    message(visibilityOnly
      ? "Preferencias de impresión guardadas para todas las vistas seleccionadas."
      : "Logo y preferencias de impresión guardados para la empresa.");
  } catch (error) {
    updateControls();
    const errors = error.data?.errors;
    message(errors ? Object.values(errors).flat().find(Boolean) || error.message : error.message, true);
  }
});

load();

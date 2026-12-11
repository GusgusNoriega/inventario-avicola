import { apiRequest } from "./api-client.js";
import { claimDispatchStation } from "./dispatch-integrity.js";
import { RetailScaleController } from "./despacho-minorista-balanza.js?v=20261207-2";
import { bindProductDispatchNumericKeypad } from "./despacho-productos-keyboards.js";
import {
  PRODUCT_DISPATCH_MAX_UNIT_PRICE,
  PRODUCT_DISPATCH_MAX_WASTE_TOTAL_GRAMS,
  productDispatchStation,
  productScaleNumber,
  productScaleReadingView,
  productWeightSource,
  buildDraftCollection,
  buildTicketPayload,
  calculationInputForWeightSource,
  calculateDraft,
  calculateLine,
  createEmptyDraft,
  createUuid,
  currencyLabel,
  effectiveProduct,
  escapeHtml,
  formatMoney,
  formatTareKilograms,
  formatWeight,
  formatWeightValue,
  resolveWeightInput,
  normalizeCatalog,
  normalizeQuickProductIds,
  normalizeWastePresets,
  priceModeLabel,
  productInitial,
  roundTo,
  searchClients,
  tareKilogramsToGrams,
  validateUnitPrice
} from "./despacho-productos-despacho-utils.js?v=20261207-3";
import { printProductDispatchTicket } from "./despacho-productos-ticket-printer.js?v=20261101";
import {
  buildProductDispatchCustomerDisplayChannelName,
  buildProductDispatchCustomerDisplayPayload,
  buildProductDispatchCustomerDisplayStorageKey,
  resolveProductDispatchCustomerDisplayPreview,
  PRODUCT_DISPATCH_CUSTOMER_DISPLAY_PRINT_TTL_MS,
  PRODUCT_DISPATCH_CUSTOMER_DISPLAY_REQUEST_TYPE,
  PRODUCT_DISPATCH_CUSTOMER_DISPLAY_RESET_TYPE
} from "./product-dispatch-customer-display.js?v=2026120704";
import {
  buildTypographyPresetValues,
  defaultTypographyValues,
  flattenTypographyControls,
  normalizeTypographyValue,
  parseTypographyPreferences,
  sanitizeTypographyValues,
  serializeTypographyPreferences,
  typographyChangedCount,
  typographyValuesEqual
} from "./despacho-productos-typography.js";

const station = document.querySelector("#productDispatchStation");
const stationNumber = Number(station.dataset.station);
const ownsDispatchStation = await claimDispatchStation(`productos-${stationNumber}`);
const stationScope = productDispatchStation(stationNumber);
const hasTwoScales = stationScope.scaleCodes.length === 2;
const apiBase = station?.dataset.apiBase || "/despacho-productos";
const currentUserId = station?.dataset.userId || "anonymous";
const PRODUCT_CUSTOMER_DISPLAY_PRODUCER_SESSION_KEY =
  `sistema-pollos-pantalla-cliente-productos-productor-v1-user-${currentUserId}${stationScope.suffix}`;
const PRODUCT_CUSTOMER_DISPLAY_INSTANCE_SESSION_KEY =
  `sistema-pollos-pantalla-cliente-productos-instancia-v1-user-${currentUserId}${stationScope.suffix}`;
const APP_SCALE_LEVELS = [67, 75, 80, 90, 100, 110, 125, 150];
const viewStorageKey = `sistema-pollos-product-dispatch-view-v1-user-${currentUserId}${stationScope.suffix}`;
const typographyStorageKey = `sistema-pollos-product-dispatch-typography-v1-user-${currentUserId}${stationScope.suffix}`;
const customerDisplayPricesStorageKey = `sistema-pollos-product-dispatch-customer-display-prices-v1-user-${currentUserId}${stationScope.suffix}`;
let customerDisplayProductPriceVisible = readCustomerDisplayPricesPreference();
const TYPOGRAPHY_GROUPS = [
  {
    id: "header",
    label: "Encabezado",
    description: "Marca, sucursal, reloj y accesos superiores.",
    controls: [
      { label: "Título principal", description: "Texto “Despacho de productos”.", variable: "--pdd-fs-header-title", defaultValue: 25, min: 18, max: 36, step: 1, target: ".pdd-brand h1" },
      { label: "Subtítulo y sucursal", description: "Nombre de la estación y nombre de la sucursal.", variable: "--pdd-fs-header-meta", defaultValue: 12, min: 9, max: 18, step: 0.5, target: ".pdd-brand p, .pdd-branch-meta span" },
      { label: "Reloj", description: "Hora mostrada en el encabezado.", variable: "--pdd-fs-header-clock", defaultValue: 18, min: 13, max: 30, step: 1, target: ".pdd-branch-meta strong" },
      { label: "Botones superiores", description: "Balanza, Configuración, Módulo y estado de conexión.", variable: "--pdd-fs-header-actions", defaultValue: 13, min: 10, max: 22, step: 1, target: ".pdd-status-chip, .pdd-icon-action, .pdd-menu-action" }
    ]
  },
  {
    id: "sections",
    label: "Títulos de secciones",
    description: "Encabezado de configuración de la pesada.",
    controls: [
      { label: "Etiqueta de pesada", description: "Texto pequeño en mayúsculas sobre la pesada.", variable: "--pdd-fs-section-label", defaultValue: 11.5, min: 9, max: 18, step: 0.5, target: ".pdd-config-head span" },
      { label: "Variación seleccionada", description: "Producto base o variación de la pesada.", variable: "--pdd-fs-section-title", defaultValue: 16, min: 12, max: 26, step: 1, target: ".pdd-config-head strong" }
    ]
  },
  {
    id: "scale",
    label: "Producto y balanza",
    description: "Imagen, peso neto, importe y captura del peso.",
    open: true,
    controls: [
      { label: "Inicial del producto", description: "Letras grandes cuando el producto no tiene imagen.", variable: "--pdd-fs-product-initial", defaultValue: 37, min: 22, max: 54, step: 1, target: ".pdd-media-placeholder b" },
      { label: "Nombre bajo la imagen", description: "Nombre mostrado dentro del cuadro del producto.", variable: "--pdd-fs-product-name", defaultValue: 12, min: 9, max: 20, step: 0.5, target: ".pdd-media-placeholder small" },
      { label: "Estado de la lectura", description: "Origen de la lectura y estado de la balanza.", variable: "--pdd-fs-scale-meta", defaultValue: 11, min: 9, max: 18, step: 0.5, target: ".pdd-scale-reading-head" },
      { label: "Peso neto principal", description: "Peso neto calculado o ingresado manualmente.", variable: "--pdd-fs-scale-weight", defaultValue: 70, min: 32, max: 96, step: 2, target: ".pdd-live-weight" },
      { label: "Unidad kg", description: "Unidad que acompaña el peso principal.", variable: "--pdd-fs-scale-unit", defaultValue: 16, min: 10, max: 28, step: 1, target: ".pdd-live-weight small" },
      { label: "Importe principal", description: "Total de la pesada actual debajo del peso neto.", variable: "--pdd-fs-scale-amount", defaultValue: 36, min: 24, max: 64, step: 2, target: ".pdd-amount-preview output" },
      { label: "Botones de captura", description: "Peso manual y Capturar peso.", variable: "--pdd-fs-scale-actions", defaultValue: 12, min: 10, max: 22, step: 1, target: ".pdd-secondary-touch, .pdd-capture-touch" }
    ]
  },
  {
    id: "fields",
    label: "Campos y peso bruto",
    description: "Cantidad, precio, tara, merma y peso bruto.",
    controls: [
      { label: "Etiquetas de campos", description: "Cantidad, precio, tara y merma.", variable: "--pdd-fs-field-label", defaultValue: 11, min: 9, max: 18, step: 0.5, target: ".pdd-field-caption" },
      { label: "Valores de campos", description: "Cantidad, precio, tara y merma.", variable: "--pdd-fs-field-value", defaultValue: 16, min: 12, max: 28, step: 1, target: ".pdd-price-input input, .pdd-touch-number-input input" },
      { label: "Ayudas de campos", description: "Forma de cobro y validaciones.", variable: "--pdd-fs-field-help", defaultValue: 11, min: 9, max: 18, step: 0.5, target: ".pdd-fields-grid small, .pdd-waste-hint" },
      { label: "Unidades", description: "Unidades junto a los valores táctiles.", variable: "--pdd-fs-field-unit", defaultValue: 12, min: 9, max: 20, step: 1, target: ".pdd-touch-number-input b" },
      { label: "Etiqueta de peso bruto", description: "Texto “Peso bruto”.", variable: "--pdd-fs-net-label", defaultValue: 11, min: 9, max: 18, step: 0.5, target: ".pdd-gross-preview > span" },
      { label: "Valor de peso bruto", description: "Lectura original de la balanza.", variable: "--pdd-fs-net-value", defaultValue: 16, min: 12, max: 30, step: 1, target: ".pdd-gross-preview strong" }
    ]
  },
  {
    id: "variations",
    label: "Variaciones",
    description: "Slider de presentaciones del producto.",
    controls: [
      { label: "Estado sin producto", description: "Aviso mostrado antes de elegir un producto.", variable: "--pdd-fs-variation-hint", defaultValue: 11, min: 9, max: 18, step: 0.5, target: ".pdd-variation-empty" },
      { label: "Nombre de la variación", description: "Nombre principal de cada presentación.", variable: "--pdd-fs-variation-name", defaultValue: 12, min: 10, max: 22, step: 0.5, target: ".pdd-variation-option b" }
    ]
  },
  {
    id: "lists",
    label: "Listas de distribución",
    description: "Encabezados, clientes y totales de las ocho listas.",
    controls: [
      { label: "Número de lista", description: "Número grande en la cabecera de cada lista.", variable: "--pdd-fs-list-number", defaultValue: 18, min: 14, max: 32, step: 1, target: ".pdd-list-number" },
      { label: "Cliente o nombre de lista", description: "Venta al público, cliente asignado o lista vacía.", variable: "--pdd-fs-list-name", defaultValue: 12, min: 10, max: 22, step: 0.5, target: ".pdd-list-card-head b, .pdd-weighing-empty td" },
      { label: "Detalle y contador", description: "Cliente opcional y cantidad de pesadas.", variable: "--pdd-fs-list-detail", defaultValue: 10, min: 9, max: 18, step: 0.5, target: ".pdd-list-card-head small, .pdd-list-count" },
      { label: "Etiquetas de totales", description: "Neto y Total al pie de cada lista.", variable: "--pdd-fs-list-total", defaultValue: 11, min: 9, max: 20, step: 0.5, target: ".pdd-list-totals" },
      { label: "Importe de la lista", description: "Monto resaltado al pie de cada lista.", variable: "--pdd-fs-list-amount", defaultValue: 13, min: 10, max: 24, step: 1, target: ".pdd-list-total-amount" }
    ]
  },
  {
    id: "weighings",
    label: "Pesadas registradas",
    description: "Cada renglón agregado dentro de una lista.",
    controls: [
      { label: "Encabezados de la tabla", description: "Títulos de producto, cantidad, neto e importe.", variable: "--pdd-fs-weighing-index", defaultValue: 11, min: 9, max: 20, step: 0.5, target: ".pdd-weighing-table th" },
      { label: "Nombre del producto pesado", description: "Producto y variación dentro de la lista.", variable: "--pdd-fs-weighing-name", defaultValue: 11, min: 9, max: 21, step: 0.5, target: ".pdd-weighing-edit > span" },
      { label: "Cantidad de la pesada", description: "Unidades registradas en cada renglón.", variable: "--pdd-fs-weighing-detail", defaultValue: 10, min: 9, max: 18, step: 0.5, target: ".pdd-weighing-quantity" },
      { label: "Peso neto de la pesada", description: "Kilogramos netos de cada renglón.", variable: "--pdd-fs-weighing-amount", defaultValue: 11, min: 9, max: 21, step: 0.5, target: ".pdd-weighing-net" },
      { label: "Importe de la pesada", description: "Total cobrado por cada renglón de la lista.", variable: "--pdd-fs-weighing-total", defaultValue: 13, min: 10, max: 24, step: 1, target: ".pdd-weighing-amount" }
    ]
  },
  {
    id: "ticket",
    label: "Ticket y acciones",
    description: "Botones laterales y total del ticket.",
    controls: [
      { label: "Títulos de acciones", description: "Asignar cliente, Guardar e imprimir.", variable: "--pdd-fs-action-title", defaultValue: 12, min: 10, max: 22, step: 0.5, target: ".pdd-rail-action b, .pdd-save-button b" },
      { label: "Detalle de acciones", description: "Explicación secundaria debajo de cada botón.", variable: "--pdd-fs-action-detail", defaultValue: 10, min: 9, max: 18, step: 0.5, target: ".pdd-rail-action small, .pdd-save-button small" },
      { label: "Etiqueta Total de la lista", description: "Texto pequeño sobre el monto principal.", variable: "--pdd-fs-ticket-label", defaultValue: 11, min: 9, max: 20, step: 0.5, target: ".pdd-ticket-total span" },
      { label: "Total principal del ticket", description: "Monto grande del ticket activo.", variable: "--pdd-fs-ticket-total", defaultValue: 18, min: 14, max: 38, step: 1, target: ".pdd-ticket-total strong" },
      { label: "Resumen del ticket", description: "Cantidad de pesadas y kilogramos netos.", variable: "--pdd-fs-ticket-detail", defaultValue: 10, min: 9, max: 20, step: 0.5, target: ".pdd-ticket-total small" }
    ]
  },
  {
    id: "notifications",
    label: "Avisos",
    description: "Confirmación de tickets guardados e impresos.",
    controls: [
      { label: "Título del aviso", description: "Título mostrado cuando se guarda un ticket.", variable: "--pdd-fs-toast-title", defaultValue: 13, min: 10, max: 24, step: 1, target: ".pdd-ticket-toast strong" },
      { label: "Detalle del aviso", description: "Información y botón de reintento de impresión.", variable: "--pdd-fs-toast-detail", defaultValue: 11, min: 9, max: 20, step: 0.5, target: ".pdd-ticket-toast span, #pddRetryPrint" }
    ]
  },
  {
    id: "dialogs",
    label: "Ventanas emergentes",
    description: "Producto, cliente, edición, balanza y peso manual.",
    controls: [
      { label: "Subtítulos de ventanas", description: "Texto pequeño superior de cada ventana.", variable: "--pdd-fs-dialog-eyebrow", defaultValue: 11, min: 9, max: 20, step: 0.5, target: ".pdd-dialog-head p" },
      { label: "Títulos de ventanas", description: "Título principal de todos los popups.", variable: "--pdd-fs-dialog-title", defaultValue: 22, min: 16, max: 38, step: 1, target: ".pdd-dialog-head h2" },
      { label: "Texto explicativo", description: "Instrucciones, mensajes y lectura técnica.", variable: "--pdd-fs-dialog-body", defaultValue: 12, min: 9, max: 22, step: 0.5, target: ".pdd-dialog-intro, .pdd-scale-message, .pdd-raw-reading" },
      { label: "Buscadores", description: "Texto escrito para buscar productos o clientes.", variable: "--pdd-fs-dialog-search", defaultValue: 16, min: 12, max: 28, step: 1, target: ".pdd-dialog-search input" },
      { label: "Etiquetas de campos", description: "Nombres de los datos editables en ventanas.", variable: "--pdd-fs-dialog-label", defaultValue: 11, min: 9, max: 20, step: 0.5, target: ".pdd-edit-grid label > span" },
      { label: "Valores de campos", description: "Números, listas y precios editables.", variable: "--pdd-fs-dialog-field", defaultValue: 16, min: 12, max: 28, step: 1, target: ".pdd-edit-grid input, .pdd-edit-grid select" },
      { label: "Nombres de tarjetas", description: "Productos, clientes y dispositivos.", variable: "--pdd-fs-dialog-item-title", defaultValue: 13, min: 10, max: 24, step: 0.5, target: ".pdd-product-option b, .pdd-client-option b" },
      { label: "Detalles de tarjetas", description: "Precio, documento y textos secundarios.", variable: "--pdd-fs-dialog-item-detail", defaultValue: 10, min: 9, max: 20, step: 0.5, target: ".pdd-product-option small, .pdd-client-option small" },
      { label: "Botones de ventanas", description: "Cancelar, guardar, aplicar y confirmar.", variable: "--pdd-fs-dialog-actions", defaultValue: 14, min: 10, max: 24, step: 1, target: ".pdd-dialog-actions button" },
      { label: "Resumen de edición", description: "Origen, peso neto y total al editar una pesada.", variable: "--pdd-fs-edit-summary", defaultValue: 12, min: 9, max: 22, step: 0.5, target: ".pdd-edit-summary" }
    ]
  }
];
const TYPOGRAPHY_CONTROLS = flattenTypographyControls(TYPOGRAPHY_GROUPS);
const TYPOGRAPHY_PRESETS = {
  compact: { label: "Compacta", factor: 0.9 },
  standard: { label: "Estándar", factor: 1 },
  large: { label: "Grande", factor: 1.15 },
  accessible: { label: "Alta legibilidad", factor: 1.22, readableFloor: 13 }
};

function getProductCustomerDisplayProducerId() {
  try {
    const existingId = sessionStorage.getItem(PRODUCT_CUSTOMER_DISPLAY_PRODUCER_SESSION_KEY);
    if (existingId) return existingId;
    const generatedId = globalThis.crypto?.randomUUID?.()
      || `productos-${currentUserId}-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    sessionStorage.setItem(PRODUCT_CUSTOMER_DISPLAY_PRODUCER_SESSION_KEY, generatedId);
    return generatedId;
  } catch {
    return globalThis.crypto?.randomUUID?.()
      || `productos-${currentUserId}-${Date.now()}-${Math.random().toString(16).slice(2)}`;
  }
}

function getProductCustomerDisplayProducerInstance() {
  const now = Date.now();
  try {
    const previous = Number(sessionStorage.getItem(PRODUCT_CUSTOMER_DISPLAY_INSTANCE_SESSION_KEY));
    const next = Number.isSafeInteger(previous) && previous > 0
      ? Math.max(now, previous + 1)
      : now;
    sessionStorage.setItem(PRODUCT_CUSTOMER_DISPLAY_INSTANCE_SESSION_KEY, String(next));
    return next;
  } catch {
    return now;
  }
}

const PRODUCT_CUSTOMER_DISPLAY_PRODUCER_BASE_ID = getProductCustomerDisplayProducerId() + stationScope.suffix;
const PRODUCT_CUSTOMER_DISPLAY_PRODUCER_INSTANCE = getProductCustomerDisplayProducerInstance();
const PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID =
  `${PRODUCT_CUSTOMER_DISPLAY_PRODUCER_BASE_ID}-${PRODUCT_CUSTOMER_DISPLAY_PRODUCER_INSTANCE}`;

const elements = {
  zoomSurface: document.querySelector("#pddZoomSurface"),
  branchName: document.querySelector("#pddBranchName"),
  clock: document.querySelector("#pddClock"),
  scaleStatus: document.querySelector("#pddScaleStatus"),
  scaleChoices: [...document.querySelectorAll("[data-pdd-scale]")],
  scaleSettings: [...document.querySelectorAll("[data-pdd-config-scale]")],
  configScaleHint: document.querySelector("#pddConfigScaleHint"),
  captureSource: document.querySelector("#pddCaptureSource"),
  openScaleSettings: document.querySelector("#pddOpenScaleSettings"),
  openCustomerDisplay: document.querySelector("#pddOpenCustomerDisplay"),
  toggleCustomerDisplayPrices: document.querySelector("#pddToggleCustomerDisplayPrices"),
  openViewSettings: document.querySelector("#pddOpenViewSettings"),
  productMedia: document.querySelector("#pddProductMedia"),
  weightSource: document.querySelector("#pddWeightSource"),
  readingState: document.querySelector("#pddReadingState"),
  liveWeight: document.querySelector("#pddLiveWeight"),
  manualWeight: document.querySelector("#pddManualWeight"),
  clearManualWeight: document.querySelector("#pddClearManualWeight"),
  captureWeight: document.querySelector("#pddCaptureWeight"),
  selectedVariantLabel: document.querySelector("#pddSelectedVariantLabel"),
  quantity: document.querySelector("#pddQuantity"),
  unitPrice: document.querySelector("#pddUnitPrice"),
  priceCurrency: document.querySelector("#pddPriceCurrency"),
  priceMode: document.querySelector("#pddPriceMode"),
  priceError: document.querySelector("#pddPriceError"),
  tare: document.querySelector("#pddTare"),
  wastePerUnit: document.querySelector("#pddWastePerUnit"),
  wastePresets: document.querySelector("#pddWastePresets"),
  wasteHint: document.querySelector("#pddWasteHint"),
  grossPreview: document.querySelector("#pddGrossPreview"),
  amountPreview: document.querySelector("#pddAmountPreview"),
  variations: document.querySelector("#pddVariations"),
  quickProducts: document.querySelector("#pddQuickProducts"),
  quickAllProducts: document.querySelector("#pddQuickAllProducts"),
  lists: document.querySelector("#pddLists"),
  assignClient: document.querySelector("#pddAssignClient"),
  clientActionLabel: document.querySelector("#pddClientActionLabel"),
  clientActionDetail: document.querySelector("#pddClientActionDetail"),
  ticketTotal: document.querySelector("#pddTicketTotal"),
  ticketSummary: document.querySelector("#pddTicketSummary"),
  save: document.querySelector("#pddSave"),
  savePrint: document.querySelector("#pddSavePrint"),
  message: document.querySelector("#pddMessage"),
  lastTicket: document.querySelector("#pddLastTicket"),
  lastTicketTitle: document.querySelector("#pddLastTicketTitle"),
  lastTicketDetail: document.querySelector("#pddLastTicketDetail"),
  retryPrint: document.querySelector("#pddRetryPrint"),
  dismissTicket: document.querySelector("#pddDismissTicket"),
  productDialog: document.querySelector("#pddProductDialog"),
  productSearch: document.querySelector("#pddProductSearch"),
  productGrid: document.querySelector("#pddProductGrid"),
  manualInput: document.querySelector("#pddManualInput"),
  numericKeypad: document.querySelector("#pddNumericKeypad"),
  clientDialog: document.querySelector("#pddClientDialog"),
  publicSale: document.querySelector("#pddPublicSale"),
  clientSearch: document.querySelector("#pddClientSearch"),
  clientList: document.querySelector("#pddClientList"),
  editDialog: document.querySelector("#pddEditDialog"),
  editForm: document.querySelector("#pddEditForm"),
  editProduct: document.querySelector("#pddEditProduct"),
  editVariation: document.querySelector("#pddEditVariation"),
  editQuantity: document.querySelector("#pddEditQuantity"),
  editWeight: document.querySelector("#pddEditWeight"),
  editTare: document.querySelector("#pddEditTare"),
  editPrice: document.querySelector("#pddEditPrice"),
  editSource: document.querySelector("#pddEditSource"),
  editCalculated: document.querySelector("#pddEditCalculated"),
  deleteWeighing: document.querySelector("#pddDeleteWeighing"),
  scaleDialog: document.querySelector("#pddScaleDialog"),
  scaleForm: document.querySelector("#pddScaleForm"),
  scaleDialogDot: document.querySelector("#pddScaleDialogDot"),
  scaleDialogStatus: document.querySelector("#pddScaleDialogStatus"),
  scaleDevice: document.querySelector("#pddScaleDevice"),
  connectBle: document.querySelector("#pddConnectBle"),
  connectSerial: document.querySelector("#pddConnectSerial"),
  baudRate: document.querySelector("#pddBaudRate"),
  dataBits: document.querySelector("#pddDataBits"),
  stopBits: document.querySelector("#pddStopBits"),
  parity: document.querySelector("#pddParity"),
  rawReading: document.querySelector("#pddRawReading"),
  scaleMessage: document.querySelector("#pddScaleMessage"),
  disconnectScale: document.querySelector("#pddDisconnectScale"),
  viewDialog: document.querySelector("#pddViewDialog"),
  quickProductForm: document.querySelector("#pddQuickProductForm"),
  quickProductCount: document.querySelector("#pddQuickProductCount"),
  quickProductSelection: document.querySelector("#pddQuickProductSelection"),
  quickProductSearch: document.querySelector("#pddQuickProductSearch"),
  quickProductResults: document.querySelector("#pddQuickProductResults"),
  saveQuickProducts: document.querySelector("#pddSaveQuickProducts"),
  quickProductStatus: document.querySelector("#pddQuickProductStatus"),
  customerDisplayTitleForm: document.querySelector("#pddCustomerDisplayTitleForm"),
  customerDisplayTitle: document.querySelector("#pddCustomerDisplayTitle"),
  saveCustomerDisplayTitle: document.querySelector("#pddSaveCustomerDisplayTitle"),
  customerDisplayTitleStatus: document.querySelector("#pddCustomerDisplayTitleStatus"),
  customerDisplayImageForm: document.querySelector("#pddCustomerDisplayImageForm"),
  customerDisplayImage: document.querySelector("#pddCustomerDisplayImage"),
  customerDisplayImagePreview: document.querySelector("#pddCustomerDisplayImagePreview"),
  customerDisplayImageFallback: document.querySelector("#pddCustomerDisplayImageFallback"),
  saveCustomerDisplayImage: document.querySelector("#pddSaveCustomerDisplayImage"),
  removeCustomerDisplayImage: document.querySelector("#pddRemoveCustomerDisplayImage"),
  customerDisplayImageStatus: document.querySelector("#pddCustomerDisplayImageStatus"),
  zoomOut: document.querySelector("#pddZoomOut"),
  zoomValue: document.querySelector("#pddZoomValue"),
  zoomIn: document.querySelector("#pddZoomIn"),
  zoomReset: document.querySelector("#pddZoomReset"),
  openTypography: document.querySelector("#pddOpenTypography"),
  wastePresetForm: document.querySelector("#pddWastePresetForm"),
  wastePresetInputs: [
    document.querySelector("#pddWastePreset1"),
    document.querySelector("#pddWastePreset2"),
    document.querySelector("#pddWastePreset3"),
    document.querySelector("#pddWastePreset4")
  ],
  saveWastePresets: document.querySelector("#pddSaveWastePresets"),
  wastePresetStatus: document.querySelector("#pddWastePresetStatus"),
  typographySummary: document.querySelector("#pddTypographySummary"),
  typographyPanel: document.querySelector("#pddTypographyPanel"),
  typographyClose: document.querySelector("#pddTypographyClose"),
  typographyDone: document.querySelector("#pddTypographyDone"),
  typographyProfile: document.querySelector("#pddTypographyProfile"),
  typographySaveStatus: document.querySelector("#pddTypographySaveStatus"),
  typographyPreview: document.querySelector("#pddTypographyPreview"),
  typographySearch: document.querySelector("#pddTypographySearch"),
  typographyControls: document.querySelector("#pddTypographyControls"),
  typographyExpandAll: document.querySelector("#pddTypographyExpandAll"),
  typographyCollapseAll: document.querySelector("#pddTypographyCollapseAll"),
  typographyResetAll: document.querySelector("#pddTypographyResetAll")
};

const state = {
  catalog: normalizeCatalog(),
  drafts: buildDraftCollection(),
  activeIndex: 0,
  selectedProductId: null,
  selectedVariationId: null,
  wastePresetSaving: false,
  quickProductSaving: false,
  customerDisplayTitleSaving: false,
  customerDisplayImageSaving: false,
  quickProductSelection: [],
  storageKey: null,
  loading: true,
  saving: false,
  editingLocalId: null,
  liveScale: {},
  pendingManualReading: null,
  captureBlockedUntil: 0,
  pendingPrintTicket: null,
  dialogFocus: new WeakMap(),
  appScale: 100,
  typography: defaultTypographyValues(TYPOGRAPHY_GROUPS),
  typographyPreset: "standard",
  typographySaveTimer: null,
  typographyHideTimer: null,
  typographyHighlightTimer: null,
  typographyHighlighted: [],
  scales: [],
  activeScaleIndex: 0,
  settingsScaleIndex: 0,
  get scale() { return this.scales[this.activeScaleIndex]; },
  get scaleCode() { return stationScope.scaleCodes[this.activeScaleIndex]; },
  get settingsScale() { return this.scales[this.settingsScaleIndex]; },
  numericKeypad: null
};

let productCustomerDisplayChannel = null;
let productCustomerDisplayStorageKey = "";
let productCustomerDisplayBranchId = "";
let productCustomerDisplayRevision = 0;
let lastProductCustomerDisplayStorageWrite = 0;
let pendingProductCustomerDisplayStoragePayload = null;
let productCustomerDisplayStorageTimer = null;
let productCustomerDisplayHeartbeatTimer = null;
let productCustomerDisplayWindow = null;
let productCustomerDisplayWindowUrl = "";
let customerDisplayImagePreviewObjectUrl = null;
const productCustomerDisplayPrintJobs = new Map();

function readCustomerDisplayPricesPreference() {
  try {
    return localStorage.getItem(customerDisplayPricesStorageKey) !== "0";
  } catch {
    return true;
  }
}

function renderCustomerDisplayPriceToggle() {
  const button = elements.toggleCustomerDisplayPrices;
  if (!button) return;
  const showProductPrice = customerDisplayProductPriceVisible;
  button.setAttribute("aria-pressed", String(showProductPrice));
  button.setAttribute(
    "aria-label",
    `${showProductPrice ? "Ocultar" : "Mostrar"} el precio del producto actual en la pantalla del cliente`
  );
  const label = button.querySelector("[data-pdd-customer-display-price-label]");
  if (label) label.textContent = showProductPrice ? "Ocultar precio" : "Mostrar precio";
}

function toggleCustomerDisplayProductPrice() {
  if (stationNumber !== 2 || state.loading || !productCustomerDisplayBranchId) return;
  customerDisplayProductPriceVisible = !customerDisplayProductPriceVisible;
  try {
    localStorage.setItem(
      customerDisplayPricesStorageKey,
      customerDisplayProductPriceVisible ? "1" : "0"
    );
  } catch {
    // La emisión en vivo funciona aunque el navegador bloquee localStorage.
  }
  renderCustomerDisplayPriceToggle();
  publishProductCustomerDisplayState(true);
}

function activeDraft() {
  return state.drafts[state.activeIndex];
}

function selectedProduct() {
  return state.catalog.products.find((product) => product.id === Number(state.selectedProductId)) || null;
}

function selectedVariation(product = selectedProduct()) {
  return product?.variations.find((variation) => variation.id === Number(state.selectedVariationId)) || null;
}

function currentSelection() {
  return effectiveProduct(selectedProduct(), selectedVariation());
}

function isManualReading(scaleState = state.liveScale) {
  return scaleState?.readingSource === "manual";
}

function calculationValuesForReading(scaleState = state.liveScale, values = captureValues()) {
  return calculationInputForWeightSource({
    ...values,
    weight_source: isManualReading(scaleState) ? "MANUAL" : state.scaleCode
  });
}

function resetCaptureQuantity() {
  elements.quantity.value = "0";
  state.numericKeypad?.refreshLabel(elements.quantity);
}

function createPendingManualReading(rawValue) {
  const weightKg = roundTo(Number(String(rawValue ?? "").trim().replace(",", ".")), 3);
  if (!Number.isFinite(weightKg) || weightKg <= 0) {
    throw new RangeError("La lectura manual debe ser un peso válido mayor que cero.");
  }

  const readingAt = new Date().toISOString();
  return {
    currentWeightKg: weightKg,
    updatedAt: readingAt,
    readingAt,
    readingSource: "manual",
    readingStatus: "stable",
    inputStatus: "stable",
    readingId: `manual-pending-${Date.now()}`,
    readingRaw: `MANUAL ${weightKg.toFixed(3)} kg`,
    lastRawValue: String(rawValue),
    isStable: true,
    isFresh: true,
    isCaptureReady: true
  };
}

function setPendingManualWeight(value) {
  try {
    state.pendingManualReading = createPendingManualReading(resolveWeightInput(value, state.pendingManualReading?.currentWeightKg));
    renderScale(state.scale.getState());
    setMessage(
      `Peso manual ${formatWeight(state.pendingManualReading.currentWeightKg)} listo como neto. Verifica producto, cantidad y precio, y presiona Capturar peso.`,
      "success"
    );
  } catch (error) {
    setMessage(errorMessage(error), "error");
  }
}

function effectiveCaptureReading(scaleState = state.scale?.getState?.() || state.liveScale) {
  const physicalState = scaleState || {};
  return state.pendingManualReading
    ? { ...physicalState, ...state.pendingManualReading }
    : physicalState;
}

function buildCurrentProductCustomerDisplayState() {
  const showCurrentProductPrice = stationNumber !== 2 || customerDisplayProductPriceVisible;
  const draft = activeDraft();
  const totals = calculateDraft(draft.items);
  const selection = currentSelection();
  const scaleWeight = Number(state.liveScale.currentWeightKg);
  const hasReading = Number.isFinite(scaleWeight) && scaleWeight > 0;
  const values = calculationValuesForReading(state.liveScale);
  const netValidation = captureNetValidation(hasReading ? scaleWeight : 0, values);
  const validation = captureValidation(hasReading ? scaleWeight : 0, selection, values);
  const line = calculateLine({
    ...values,
    read_weight_kg: hasReading ? scaleWeight : 0,
    price_mode: selection?.price_mode
  });
  const isManual = isManualReading(state.liveScale);
  const isPhysical = !isManual && (
    state.liveScale.connectionMode === "ble"
    || state.liveScale.connectionMode === "serial"
    || state.liveScale.readingSource === "ble"
    || state.liveScale.readingSource === "serial"
  );
  const preview = resolveProductDispatchCustomerDisplayPreview({
    hasReading,
    netWeightKg: line.net_weight_kg,
    amount: line.amount,
    calculationAvailable: Boolean(!netValidation.message && line.net_weight_kg > 0),
    amountAvailable: Boolean(selection && !validation.message && line.amount >= 0.01),
    isPhysical,
    isFresh: isManual || Boolean(state.liveScale.isFresh),
    connectionMatches: isManual || state.liveScale.status === "connected",
    isExpired: isPhysical && !state.liveScale.isFresh,
    status: isManual
      ? "manual"
      : (state.liveScale.isCaptureReady ? "stable" : "live")
  });
  const client = clientById(draft.client_id);
  const currentPrice = Number(values.unit_price);
  const lastCapturedItem = draft.items[draft.items.length - 1] || null;
  const lastCapturedMatchesSelection = Boolean(
    selection
    && lastCapturedItem
    && Number(lastCapturedItem.product_id) === selection.product_id
    && Number(lastCapturedItem.variation_id || 0) === Number(selection.variation_id || 0)
  );
  const capturedLine = !hasReading && lastCapturedMatchesSelection ? lastCapturedItem : null;
  const displayedManualWeight = hasReading
    ? isManual
    : capturedLine?.weight_source === "MANUAL";
  const currentProduct = stationNumber === 2 && selection
    ? {
        name: selection.display_name,
        imageUrl: selection.image_url || selectedProduct()?.image_url || "",
        price: showCurrentProductPrice && Number.isFinite(currentPrice) && currentPrice > 0
          ? currentPrice
          : null,
        priceMode: priceModeLabel(selection.price_mode),
        grossWeightKg: hasReading && !isManual
          ? line.read_weight_kg
          : (capturedLine && !displayedManualWeight ? capturedLine.read_weight_kg : null),
        tareGrams: hasReading ? values.tare_grams : (capturedLine?.tare_grams ?? values.tare_grams),
        netWeightKg: hasReading ? line.net_weight_kg : (capturedLine?.net_weight_kg ?? null),
        manual: Boolean(displayedManualWeight)
      }
    : null;

  return buildProductDispatchCustomerDisplayPayload({
    branchId: productCustomerDisplayBranchId,
    userId: currentUserId,
    producerId: PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID,
    producerInstance: PRODUCT_CUSTOMER_DISPLAY_PRODUCER_INSTANCE,
    revision: ++productCustomerDisplayRevision,
    updatedAt: new Date().toISOString(),
    printingUntil: Math.max(0, ...productCustomerDisplayPrintJobs.values()),
    companyTitle: state.catalog.customer_display_title,
    ...(stationNumber === 2
      ? { companyImageUrl: state.catalog.customer_display_image_url }
      : {}),
    activeList: {
      number: state.activeIndex + 1,
      customer: client?.name || "Venta al público",
      rows: draft.items.map((item) => {
        const calculated = calculateLine(item);
        return {
          name: itemDisplayName(item),
          quantity: calculated.quantity,
          netWeightKg: calculated.net_weight_kg,
          amount: calculated.amount
        };
      }),
      totals: {
        quantity: totals.quantity,
        netWeightKg: totals.net_weight_kg,
        amount: totals.amount
      }
    },
    preview,
    ...(stationNumber === 2 ? { showCurrentProductPrice } : {}),
    ...(stationNumber === 2 ? { selectedScaleNumber: state.activeScaleIndex + 1 } : {}),
    ...(currentProduct ? { currentProduct } : {}),
    currency: state.catalog.currency
  });
}

function flushProductCustomerDisplayStorage() {
  if (!productCustomerDisplayStorageKey || !pendingProductCustomerDisplayStoragePayload) return;
  try {
    localStorage.setItem(
      productCustomerDisplayStorageKey,
      JSON.stringify(pendingProductCustomerDisplayStoragePayload)
    );
    lastProductCustomerDisplayStorageWrite = Date.now();
    pendingProductCustomerDisplayStoragePayload = null;
  } catch {
    // BroadcastChannel mantiene la pantalla en vivo si localStorage no está disponible.
  }
}

function persistProductCustomerDisplayState(payload, forceStorage = false) {
  if (!productCustomerDisplayStorageKey) return;
  pendingProductCustomerDisplayStoragePayload = payload;
  const remainingDelay = Math.max(
    100 - (Date.now() - lastProductCustomerDisplayStorageWrite),
    0
  );
  if (forceStorage || remainingDelay === 0) {
    if (productCustomerDisplayStorageTimer) {
      globalThis.clearTimeout(productCustomerDisplayStorageTimer);
      productCustomerDisplayStorageTimer = null;
    }
    flushProductCustomerDisplayStorage();
    return;
  }
  if (!productCustomerDisplayStorageTimer) {
    productCustomerDisplayStorageTimer = globalThis.setTimeout(() => {
      productCustomerDisplayStorageTimer = null;
      flushProductCustomerDisplayStorage();
    }, remainingDelay);
  }
}

function publishProductCustomerDisplayState(forceStorage = false) {
  if (!productCustomerDisplayBranchId || state.loading) return;
  const payload = buildCurrentProductCustomerDisplayState();
  productCustomerDisplayChannel?.postMessage(payload);
  persistProductCustomerDisplayState(payload, forceStorage);
}

function productCustomerDisplayRequestMatches(payload) {
  return Boolean(
    payload?.type === PRODUCT_DISPATCH_CUSTOMER_DISPLAY_REQUEST_TYPE
    && String(payload.branchId || "") === productCustomerDisplayBranchId
    && String(payload.userId || "") === String(currentUserId)
    && payload.producerId === PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID
  );
}

function initializeProductCustomerDisplaySync() {
  const branchId = String(state.catalog.branch?.id || "").trim();
  if (!branchId) return;

  if (productCustomerDisplayBranchId && productCustomerDisplayBranchId !== branchId) {
    resetProductCustomerDisplay();
  }
  productCustomerDisplayChannel?.close();
  productCustomerDisplayChannel = null;
  productCustomerDisplayBranchId = branchId;
  if (elements.toggleCustomerDisplayPrices) {
    elements.toggleCustomerDisplayPrices.disabled = false;
  }
  productCustomerDisplayStorageKey = buildProductDispatchCustomerDisplayStorageKey(
    branchId,
    currentUserId,
    PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID
  );

  if ("BroadcastChannel" in globalThis) {
    productCustomerDisplayChannel = new BroadcastChannel(
      buildProductDispatchCustomerDisplayChannelName(
        branchId,
        currentUserId,
        PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID
      )
    );
    productCustomerDisplayChannel.addEventListener("message", (event) => {
      if (productCustomerDisplayRequestMatches(event.data)) {
        publishProductCustomerDisplayState(true);
      }
    });
  }

  if (productCustomerDisplayHeartbeatTimer) {
    globalThis.clearInterval(productCustomerDisplayHeartbeatTimer);
  }
  productCustomerDisplayHeartbeatTimer = globalThis.setInterval(
    () => publishProductCustomerDisplayState(),
    2000
  );
  publishProductCustomerDisplayState(true);
}

function resetProductCustomerDisplay() {
  if (!productCustomerDisplayBranchId) return;
  productCustomerDisplayChannel?.postMessage({
    type: PRODUCT_DISPATCH_CUSTOMER_DISPLAY_RESET_TYPE,
    branchId: productCustomerDisplayBranchId,
    userId: String(currentUserId),
    producerId: PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID
  });
  try {
    if (productCustomerDisplayStorageKey) {
      localStorage.removeItem(productCustomerDisplayStorageKey);
    }
  } catch {
    // El receptor también elimina información vencida por tiempo.
  }
}

function openProductCustomerDisplay(event) {
  event.preventDefault();
  if (!elements.openCustomerDisplay?.href || !productCustomerDisplayBranchId || state.loading) {
    setMessage("Espera a que termine de cargar la estación.", "error");
    return;
  }

  publishProductCustomerDisplayState(true);
  const displayUrl = new URL(elements.openCustomerDisplay.href, globalThis.location.href);
  displayUrl.searchParams.set("source", PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID);
  displayUrl.searchParams.set("branch", productCustomerDisplayBranchId);
  displayUrl.searchParams.set("user", String(currentUserId));
  if (
    productCustomerDisplayWindow
    && !productCustomerDisplayWindow.closed
    && productCustomerDisplayWindowUrl === displayUrl.toString()
  ) {
    // Reutilizar la ventana evita recargarla y perder el monitor o pantalla completa.
    productCustomerDisplayWindow.focus();
    return;
  }
  const displayWindow = globalThis.open(
    displayUrl.toString(),
    `pantalla-cliente-productos-${PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID}`,
    "popup=yes,width=1366,height=768,resizable=yes,scrollbars=no"
  );
  if (displayWindow) {
    productCustomerDisplayWindow = displayWindow;
    productCustomerDisplayWindowUrl = displayUrl.toString();
    displayWindow.focus();
    return;
  }
  setMessage("El navegador bloqueó la pantalla del cliente. Permite ventanas emergentes.", "error");
}

function blockCaptureBriefly(durationMs = 650) {
  state.captureBlockedUntil = Date.now() + durationMs;
  window.setTimeout(() => {
    if (Date.now() >= state.captureBlockedUntil) renderCapturePreview();
  }, durationMs + 25);
}

function clientById(id) {
  return state.catalog.clients.find((client) => client.id === Number(id)) || null;
}

function errorMessage(error) {
  const errors = error?.data?.errors;
  if (errors && typeof errors === "object") {
    const first = Object.values(errors).flat().find(Boolean);
    if (first) return String(first);
  }
  return error?.message || "No se pudo completar la operación.";
}

function setMessage(message, tone = "") {
  elements.message.textContent = message;
  elements.message.classList.toggle("is-error", tone === "error");
  elements.message.classList.toggle("is-success", tone === "success");

  document.querySelectorAll(".pdd-dialog-message").forEach((notice) => notice.remove());
  const openDialog = document.querySelector("dialog.pdd-dialog[open]");
  const dialogContent = openDialog?.querySelector(":scope > form, :scope > section");
  if (tone === "error" && dialogContent) {
    const notice = document.createElement("p");
    notice.className = "pdd-dialog-message";
    notice.setAttribute("role", "alert");
    notice.textContent = message;
    const actions = dialogContent.querySelector(".pdd-dialog-actions");
    dialogContent.insertBefore(notice, actions || null);
  }
}

function openDialog(dialog, focusTarget = null) {
  if (!dialog) return;
  dialog.querySelectorAll(".pdd-dialog-message").forEach((notice) => notice.remove());
  if (!dialog.open) {
    state.dialogFocus.set(dialog, document.activeElement);
    dialog.showModal();
  }
  window.setTimeout(() => (focusTarget || dialog.querySelector("input,button,select"))?.focus(), 0);
}

function closeDialog(dialog) {
  dialog?.querySelectorAll(".pdd-dialog-message").forEach((notice) => notice.remove());
  if (dialog?.open) dialog.close();
}

function normalizeAppScale(value) {
  const numeric = Number(value);
  return APP_SCALE_LEVELS.includes(numeric) ? numeric : 100;
}

function storedAppScale() {
  try {
    const saved = JSON.parse(localStorage.getItem(viewStorageKey) || "null");
    return normalizeAppScale(saved?.scale ?? saved);
  } catch {
    return 100;
  }
}

function renderAppScale() {
  elements.zoomValue.textContent = `${state.appScale}%`;
  elements.zoomValue.value = `${state.appScale}%`;
  elements.zoomOut.disabled = state.appScale === APP_SCALE_LEVELS[0];
  elements.zoomIn.disabled = state.appScale === APP_SCALE_LEVELS.at(-1);
  elements.zoomReset.disabled = state.appScale === 100;
}

function applyAppScale(value, persist = true) {
  state.appScale = normalizeAppScale(value);
  const scale = state.appScale / 100;
  const layoutPercent = (100 / scale).toFixed(6);
  elements.zoomSurface.style.setProperty("--pdd-app-layout-width", `${layoutPercent}%`);
  elements.zoomSurface.style.setProperty("--pdd-app-layout-height-vh", `${layoutPercent}vh`);
  elements.zoomSurface.style.setProperty("--pdd-app-layout-height-dvh", `${layoutPercent}dvh`);
  elements.zoomSurface.style.zoom = String(scale);
  if (window.matchMedia("(min-width: 861px)").matches) window.scrollTo(0, 0);
  renderAppScale();

  if (!persist) return;
  try {
    localStorage.setItem(viewStorageKey, JSON.stringify({ version: 1, scale: state.appScale }));
  } catch {
    // El ajuste sigue funcionando durante esta visita aunque el navegador bloquee el almacenamiento.
  }
}

function stepAppScale(direction) {
  const currentIndex = Math.max(0, APP_SCALE_LEVELS.indexOf(state.appScale));
  const nextIndex = Math.max(0, Math.min(APP_SCALE_LEVELS.length - 1, currentIndex + direction));
  applyAppScale(APP_SCALE_LEVELS[nextIndex]);
}

function typographyControl(variable) {
  return TYPOGRAPHY_CONTROLS.find((control) => control.variable === variable) || null;
}

function typographyPresetValues(preset) {
  const options = TYPOGRAPHY_PRESETS[preset] || TYPOGRAPHY_PRESETS.standard;
  return buildTypographyPresetValues(TYPOGRAPHY_GROUPS, options);
}

function detectTypographyPreset() {
  return Object.keys(TYPOGRAPHY_PRESETS).find((preset) => (
    typographyValuesEqual(TYPOGRAPHY_GROUPS, state.typography, typographyPresetValues(preset))
  )) || "custom";
}

function setTypographySaveStatus(message, tone = "") {
  if (!elements.typographySaveStatus) return;
  elements.typographySaveStatus.textContent = message;
  elements.typographySaveStatus.classList.toggle("is-saving", tone === "saving");
  elements.typographySaveStatus.classList.toggle("is-session-only", tone === "session-only");
}

function storedTypographyPreferences(serialized = undefined) {
  try {
    const source = serialized === undefined ? localStorage.getItem(typographyStorageKey) : serialized;
    return parseTypographyPreferences(TYPOGRAPHY_GROUPS, source);
  } catch {
    return {
      valid: false,
      preset: "standard",
      values: defaultTypographyValues(TYPOGRAPHY_GROUPS)
    };
  }
}

function applyTypographyValue(variable, value) {
  const control = typographyControl(variable);
  if (!control) return;
  const normalized = normalizeTypographyValue(control, value);
  state.typography[variable] = normalized;
  document.documentElement.style.setProperty(variable, `${normalized}px`);
}

function applyTypographyValues(values) {
  state.typography = sanitizeTypographyValues(TYPOGRAPHY_GROUPS, values);
  TYPOGRAPHY_CONTROLS.forEach((control) => {
    document.documentElement.style.setProperty(control.variable, `${state.typography[control.variable]}px`);
  });
}

function updateTypographyOverview() {
  const preset = detectTypographyPreset();
  const changed = typographyChangedCount(TYPOGRAPHY_GROUPS, state.typography);
  state.typographyPreset = preset;

  if (elements.typographyProfile) {
    elements.typographyProfile.textContent = preset === "custom"
      ? "Perfil personalizado"
      : `Perfil ${TYPOGRAPHY_PRESETS[preset].label.toLocaleLowerCase("es")}`;
  }
  if (elements.typographySummary) {
    elements.typographySummary.textContent = changed === 0
      ? `Tamaño estándar · ${TYPOGRAPHY_CONTROLS.length} ajustes independientes disponibles.`
      : `${changed} de ${TYPOGRAPHY_CONTROLS.length} tamaños personalizados · guardado automático.`;
  }
  document.querySelectorAll("[data-pdd-typography-preset]").forEach((button) => {
    const active = button.dataset.pddTypographyPreset === preset;
    button.classList.toggle("is-active", active);
    button.setAttribute("aria-pressed", String(active));
  });
}

function persistTypographyNow() {
  if (state.typographySaveTimer) {
    window.clearTimeout(state.typographySaveTimer);
    state.typographySaveTimer = null;
  }
  state.typographyPreset = detectTypographyPreset();
  try {
    localStorage.setItem(
      typographyStorageKey,
      serializeTypographyPreferences(TYPOGRAPHY_GROUPS, state.typography, state.typographyPreset)
    );
    setTypographySaveStatus("Cambios guardados", "");
    return true;
  } catch {
    setTypographySaveStatus("Activos sólo durante esta visita", "session-only");
    return false;
  }
}

function scheduleTypographyPersistence() {
  if (state.typographySaveTimer) window.clearTimeout(state.typographySaveTimer);
  setTypographySaveStatus("Guardando cambios…", "saving");
  state.typographySaveTimer = window.setTimeout(persistTypographyNow, 180);
}

function normalizeSearchText(value) {
  return String(value || "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLocaleLowerCase("es")
    .trim();
}

function typographyControlMarkup(control, groupIndex, controlIndex) {
  const value = state.typography[control.variable];
  const inputId = `pddTypographyRange-${groupIndex}-${controlIndex}`;
  const numberId = `pddTypographyNumber-${groupIndex}-${controlIndex}`;
  const isSmall = value < 10;

  return `
    <article class="pdd-typography-control ${isSmall ? "is-small" : ""}" data-pdd-typography-row="${escapeHtml(control.variable)}">
      <div class="pdd-typography-control-head">
        <label for="${inputId}">${escapeHtml(control.label)}</label>
        <output class="pdd-typography-current" data-pdd-typography-current="${escapeHtml(control.variable)}">${value}px</output>
        <small>${escapeHtml(control.description)}</small>
        <span class="pdd-typography-warning">Tamaño muy pequeño: comprueba que siga siendo legible.</span>
      </div>
      <div class="pdd-typography-inputs">
        <button type="button" data-pdd-typography-step="-1" data-pdd-typography-variable="${escapeHtml(control.variable)}" aria-label="Disminuir ${escapeHtml(control.label)}">−</button>
        <input id="${inputId}" type="range" min="${control.min}" max="${control.max}" step="${control.step}" value="${value}" data-pdd-typography-range="${escapeHtml(control.variable)}" aria-label="${escapeHtml(control.label)}" aria-valuetext="${value} píxeles">
        <label class="pdd-typography-number" for="${numberId}">
          <input id="${numberId}" type="number" min="${control.min}" max="${control.max}" step="${control.step}" value="${value}" inputmode="none" data-pdd-typography-number="${escapeHtml(control.variable)}" aria-label="Valor exacto de ${escapeHtml(control.label)} en píxeles" data-pdd-keyboard="numeric" readonly virtualkeyboardpolicy="manual">
          <span>px</span>
        </label>
        <button type="button" data-pdd-typography-step="1" data-pdd-typography-variable="${escapeHtml(control.variable)}" aria-label="Aumentar ${escapeHtml(control.label)}">＋</button>
        <button class="pdd-typography-reset-one" type="button" data-pdd-typography-reset="${escapeHtml(control.variable)}" aria-label="Restablecer ${escapeHtml(control.label)}" title="Restablecer este tamaño">↺</button>
      </div>
    </article>
  `;
}

function renderTypographyControls(search = elements.typographySearch?.value || "") {
  if (!elements.typographyControls) return;
  const query = normalizeSearchText(search);
  const groups = TYPOGRAPHY_GROUPS.map((group, groupIndex) => {
    const groupMatches = normalizeSearchText(`${group.label} ${group.description}`).includes(query);
    const controls = query && !groupMatches
      ? group.controls.filter((control) => normalizeSearchText(`${control.label} ${control.description}`).includes(query))
      : group.controls;
    if (!controls.length) return "";

    return `
      <details class="pdd-typography-group" data-pdd-typography-group="${escapeHtml(group.id)}" ${query || group.open ? "open" : ""}>
        <summary>
          <span><b>${escapeHtml(group.label)}</b><small>${escapeHtml(group.description)} · ${controls.length} ${controls.length === 1 ? "ajuste" : "ajustes"}</small></span>
        </summary>
        <div class="pdd-typography-group-body">
          <button class="pdd-typography-reset-group" type="button" data-pdd-typography-reset-group="${escapeHtml(group.id)}">Restablecer este grupo</button>
          ${controls.map((control) => typographyControlMarkup(control, groupIndex, group.controls.indexOf(control))).join("")}
        </div>
      </details>
    `;
  }).join("");

  elements.typographyControls.innerHTML = groups || `
    <div class="pdd-typography-empty">
      <strong>No encontramos ese ajuste</strong>
      <span>Prueba con peso, lista, título, botón, total o ventana.</span>
    </div>
  `;
}

function syncTypographyInputs(variable = null) {
  const controls = variable ? [typographyControl(variable)].filter(Boolean) : TYPOGRAPHY_CONTROLS;
  controls.forEach((control) => {
    const value = state.typography[control.variable];
    elements.typographyControls?.querySelectorAll(`[data-pdd-typography-range="${control.variable}"]`).forEach((input) => {
      input.value = value;
      input.setAttribute("aria-valuetext", `${value} píxeles`);
    });
    elements.typographyControls?.querySelectorAll(`[data-pdd-typography-number="${control.variable}"]`).forEach((input) => {
      input.value = value;
    });
    elements.typographyControls?.querySelectorAll(`[data-pdd-typography-current="${control.variable}"]`).forEach((output) => {
      output.textContent = `${value}px`;
    });
    elements.typographyControls?.querySelectorAll(`[data-pdd-typography-row="${control.variable}"]`).forEach((row) => {
      row.classList.toggle("is-small", value < 10);
    });
  });
}

function updateTypographyPreview(control, value) {
  if (!elements.typographyPreview || !control) return;
  elements.typographyPreview.style.setProperty("--pdd-typography-preview-size", `${value}px`);
  elements.typographyPreview.querySelector("span").textContent = `Vista: ${control.label}`;
  elements.typographyPreview.querySelector("strong").textContent = control.variable.includes("ticket-total")
    ? "S/ 98.70"
    : control.variable.includes("weight") || control.variable.includes("net")
      ? "12.450 kg"
      : "Aa 123.45";
  elements.typographyPreview.querySelector("small").textContent = control.description;
}

function highlightTypographyTarget(control) {
  state.typographyHighlighted.forEach((element) => element.classList.remove("pdd-typography-target-highlight"));
  state.typographyHighlighted = [];
  if (state.typographyHighlightTimer) window.clearTimeout(state.typographyHighlightTimer);
  if (!control?.target) return;

  state.typographyHighlighted = Array.from(document.querySelectorAll(control.target))
    .filter((element) => !elements.typographyPanel?.contains(element))
    .slice(0, 24);
  state.typographyHighlighted.forEach((element) => {
    element.classList.remove("pdd-typography-target-highlight");
    void element.offsetWidth;
    element.classList.add("pdd-typography-target-highlight");
  });
  state.typographyHighlightTimer = window.setTimeout(() => {
    state.typographyHighlighted.forEach((element) => element.classList.remove("pdd-typography-target-highlight"));
    state.typographyHighlighted = [];
  }, 840);
}

function updateTypography(variable, value, persist = true) {
  const control = typographyControl(variable);
  if (!control) return;
  applyTypographyValue(variable, value);
  syncTypographyInputs(variable);
  updateTypographyPreview(control, state.typography[variable]);
  updateTypographyOverview();
  highlightTypographyTarget(control);
  if (persist) scheduleTypographyPersistence();
}

function applyTypographyPreset(preset) {
  if (!TYPOGRAPHY_PRESETS[preset]) return;
  applyTypographyValues(typographyPresetValues(preset));
  syncTypographyInputs();
  updateTypographyOverview();
  updateTypographyPreview(TYPOGRAPHY_GROUPS[2].controls[3], state.typography["--pdd-fs-scale-weight"]);
  highlightTypographyTarget(TYPOGRAPHY_GROUPS[2].controls[3]);
  persistTypographyNow();
}

function resetTypographyGroup(groupId) {
  const group = TYPOGRAPHY_GROUPS.find((candidate) => candidate.id === groupId);
  if (!group) return;
  group.controls.forEach((control) => applyTypographyValue(control.variable, control.defaultValue));
  syncTypographyInputs();
  updateTypographyOverview();
  updateTypographyPreview(group.controls[0], state.typography[group.controls[0].variable]);
  highlightTypographyTarget(group.controls[0]);
  persistTypographyNow();
}

function resetAllTypography() {
  applyTypographyValues(defaultTypographyValues(TYPOGRAPHY_GROUPS));
  syncTypographyInputs();
  updateTypographyOverview();
  updateTypographyPreview(TYPOGRAPHY_GROUPS[2].controls[3], state.typography["--pdd-fs-scale-weight"]);
  try {
    localStorage.removeItem(typographyStorageKey);
    setTypographySaveStatus("Todos los tamaños fueron restablecidos", "");
  } catch {
    setTypographySaveStatus("Restablecidos sólo durante esta visita", "session-only");
  }
}

function openTypographyPanel() {
  if (!elements.typographyPanel) return;
  closeDialog(elements.viewDialog);
  if (state.typographyHideTimer) window.clearTimeout(state.typographyHideTimer);
  elements.typographyPanel.hidden = false;
  elements.typographyPanel.setAttribute("aria-hidden", "false");
  elements.openTypography?.setAttribute("aria-expanded", "true");
  renderTypographyControls();
  updateTypographyOverview();
  window.requestAnimationFrame(() => elements.typographyPanel.classList.add("is-open"));
  window.setTimeout(() => elements.typographySearch?.focus(), 40);
}

function closeTypographyPanel() {
  if (!elements.typographyPanel || elements.typographyPanel.hidden) return;
  persistTypographyNow();
  elements.typographyPanel.classList.remove("is-open");
  elements.typographyPanel.setAttribute("aria-hidden", "true");
  elements.openTypography?.setAttribute("aria-expanded", "false");
  state.typographyHideTimer = window.setTimeout(() => {
    elements.typographyPanel.hidden = true;
    state.typographyHideTimer = null;
  }, 250);
  elements.openViewSettings?.focus();
}

function initializeTypography() {
  const restored = storedTypographyPreferences();
  applyTypographyValues(restored.values);
  renderTypographyControls("");
  updateTypographyOverview();
  updateTypographyPreview(TYPOGRAPHY_GROUPS[2].controls[3], state.typography["--pdd-fs-scale-weight"]);
  if (!restored.valid) setTypographySaveStatus("Se recuperaron los tamaños predeterminados", "session-only");
}

function storageRead() {
  if (!state.storageKey) return null;
  try {
    const parsed = JSON.parse(localStorage.getItem(state.storageKey) || "null");
    return Array.isArray(parsed?.drafts) ? parsed.drafts : null;
  } catch {
    return null;
  }
}

function persistDrafts() {
  if (!state.storageKey || !ownsDispatchStation()) return;
  try {
    activeDraft().updated_at = new Date().toISOString();
    localStorage.setItem(state.storageKey, JSON.stringify({ version: 1, drafts: state.drafts }));
  } catch {
    setMessage("Las listas funcionan, pero este navegador no permitió guardar el borrador local.", "error");
  }
}

function initializeDraftStorage() {
  const branchId = state.catalog.branch?.id || "default";
  const userId = state.catalog.user?.id || currentUserId;
  state.storageKey = stationScope.draftsKey(userId, branchId);
  state.drafts = buildDraftCollection(storageRead());
}

function captureUnitPrice() {
  return Number(String(elements.unitPrice.value || "").replace(",", "."));
}

function setCapturePrice(value) {
  const price = Number(value);
  elements.unitPrice.value = Number.isFinite(price) && price > 0 ? price.toFixed(2) : "";
  state.numericKeypad?.refreshLabel(elements.unitPrice);
}

function useCatalogPrice() {
  const selection = currentSelection();
  setCapturePrice(selection?.price);
}

function mediaMarkup(name, imageUrl, altPrefix = "Imagen de") {
  if (imageUrl) {
    return `<img src="${escapeHtml(imageUrl)}" alt="${escapeHtml(`${altPrefix} ${name}`)}" data-pdd-image-fallback="${escapeHtml(name)}">`;
  }
  return `<span class="pdd-media-placeholder has-name"><b>${escapeHtml(productInitial(name))}</b><small>${escapeHtml(name)}</small></span>`;
}

function configuredQuickProducts() {
  const productsById = new Map(state.catalog.products.map((product) => [Number(product.id), product]));
  return normalizeQuickProductIds(state.catalog.quick_product_ids, state.catalog.products)
    .map((id) => productsById.get(id))
    .filter(Boolean);
}

function renderQuickProducts() {
  const products = configuredQuickProducts();
  if (!products.length) {
    elements.quickProducts.innerHTML = '<span class="pdd-quick-empty">Sin productos</span>';
    return;
  }

  elements.quickProducts.innerHTML = products.map((product) => {
    const active = Number(product.id) === Number(state.selectedProductId);
    const visual = product.image_url
      ? `<img src="${escapeHtml(product.image_url)}" alt="" loading="lazy" data-pdd-quick-image-fallback="${escapeHtml(product.name)}">`
      : `<span class="pdd-quick-product-placeholder" aria-hidden="true">${escapeHtml(productInitial(product.name))}</span>`;
    return `<button class="pdd-quick-product${active ? " is-active" : ""}" type="button" data-pdd-quick-product-id="${product.id}" aria-pressed="${active}" aria-label="Seleccionar ${escapeHtml(product.name)}">
      <span class="pdd-quick-product-media">${visual}</span><strong title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</strong>
    </button>`;
  }).join("");
}

function renderSelectedProduct() {
  const product = selectedProduct();
  const variation = selectedVariation(product);
  const selection = effectiveProduct(product, variation);

  if (!selection) {
    elements.selectedVariantLabel.textContent = "Producto base";
    elements.productMedia.innerHTML = '<span class="pdd-media-placeholder"><b>?</b><small>Elige un producto</small></span>';
    elements.unitPrice.disabled = true;
    elements.priceCurrency.textContent = currencyLabel(state.catalog.currency);
    elements.priceMode.textContent = "Sin producto";
  } else {
    elements.selectedVariantLabel.textContent = selection.variation_name || "Producto base";
    elements.productMedia.innerHTML = mediaMarkup(selection.display_name, selection.image_url);
    elements.unitPrice.disabled = state.saving;
    elements.priceCurrency.textContent = currencyLabel(state.catalog.currency);
    elements.priceMode.textContent = priceModeLabel(selection.price_mode);
  }

  renderVariations();
  renderQuickProducts();
  renderWastePresets();
  renderCapturePreview();
}

function renderVariations() {
  const product = selectedProduct();
  if (!product) {
    elements.variations.innerHTML = '<span class="pdd-variation-empty">Elige producto</span>';
    return;
  }

  const options = [{
    id: null,
    name: "Producto base",
    image_url: product.image_url
  }, ...product.variations];

  elements.variations.innerHTML = options.map((variation) => {
    const active = variation.id === null
      ? state.selectedVariationId === null
      : Number(variation.id) === Number(state.selectedVariationId);
    const visual = variation.image_url
      ? `<img src="${escapeHtml(variation.image_url)}" alt="" data-pdd-image-fallback="${escapeHtml(variation.name)}">`
      : `<i>${escapeHtml(productInitial(variation.name))}</i>`;
    return `<button class="pdd-variation-option${active ? " is-active" : ""}" type="button" role="option" aria-selected="${active}" data-pdd-variation-id="${variation.id ?? "base"}">
      ${visual}<b>${escapeHtml(variation.name)}</b>
    </button>`;
  }).join("");
}

function captureValues() {
  const rawQuantity = Number(elements.quantity.value);
  const quantity = Math.max(0, Math.round(Number.isFinite(rawQuantity) ? rawQuantity : 0));
  const wasteGramsPerUnit = Number(elements.wastePerUnit.value);
  const tareGrams = tareKilogramsToGrams(elements.tare.value);
  return {
    quantity,
    waste_grams_per_unit: wasteGramsPerUnit,
    waste_total_grams: wasteGramsPerUnit * quantity,
    tare_grams: tareGrams,
    unit_price: captureUnitPrice()
  };
}

function renderWastePresets() {
  const current = Number(elements.wastePerUnit.value);
  elements.wastePresets.innerHTML = state.catalog.waste_presets.map((preset, index) => {
    const active = current === preset;
    return `<button class="${active ? "is-active" : ""}" type="button" data-pdd-waste-preset="${index}" aria-pressed="${active}"><span>M${index + 1}</span><strong>${preset.toLocaleString("es-PE")} g</strong></button>`;
  }).join("");
}

function setWastePerUnit(value) {
  elements.wastePerUnit.value = String(Math.max(0, Math.round(Number(value) || 0)));
  state.numericKeypad?.refreshLabel(elements.wastePerUnit);
  renderWastePresets();
}

function useCatalogWaste() {
  const selection = currentSelection();
  if (selection) setWastePerUnit(selection.waste_grams_per_unit);
}

function captureNetValidation(
  weightKg = Number(state.liveScale.currentWeightKg),
  values = calculationValuesForReading(state.liveScale)
) {
  if (!Number.isSafeInteger(values.waste_grams_per_unit)
    || values.waste_grams_per_unit < 0
    || values.waste_grams_per_unit > Number(elements.wastePerUnit.max)) {
    return { message: "Merma/u inválida.", target: elements.wastePerUnit };
  }
  if (values.waste_total_grams > PRODUCT_DISPATCH_MAX_WASTE_TOTAL_GRAMS) {
    return { message: "Merma total supera el máximo.", target: elements.wastePerUnit };
  }
  if (!Number.isSafeInteger(values.tare_grams)
    || values.tare_grams < 0
    || values.tare_grams > Number(elements.tare.max) * 1000) {
    return { message: "Ingresa una tara válida en kg, con hasta 3 decimales.", target: elements.tare };
  }
  if (Number.isFinite(weightKg) && weightKg > 0
    && values.tare_grams >= Math.round(weightKg * 1000) + values.waste_total_grams) {
    return { message: "Peso + merma deben superar la tara.", target: elements.tare };
  }

  return { message: "", target: null };
}

function captureValidation(
  weightKg = Number(state.liveScale.currentWeightKg),
  selection = currentSelection(),
  values = calculationValuesForReading(state.liveScale)
) {
  const netValidation = captureNetValidation(weightKg, values);
  if (netValidation.message) return netValidation;
  if (selection) {
    const priceError = validateUnitPrice(elements.unitPrice.value, PRODUCT_DISPATCH_MAX_UNIT_PRICE);
    if (priceError) return { message: priceError, target: elements.unitPrice };

    if (Number.isFinite(weightKg) && weightKg > 0) {
      const line = calculateLine({
        ...values,
        read_weight_kg: weightKg,
        price_mode: selection.price_mode
      });
      if (line.amount < 0.01) {
        return { message: "El importe de la pesada debe ser mínimo 0.01.", target: elements.unitPrice };
      }
    }
  }
  return { message: "", target: null };
}

function renderCapturePreview() {
  const selection = currentSelection();
  const scaleWeight = Number(state.liveScale.currentWeightKg);
  const hasDisplayedWeight = state.liveScale.currentWeightKg != null && Number.isFinite(scaleWeight) && scaleWeight >= 0;
  const hasWeight = Number.isFinite(scaleWeight) && scaleWeight > 0;
  renderWastePresets();
  const values = calculationValuesForReading(state.liveScale);
  const validation = captureValidation(hasWeight ? scaleWeight : 0, selection, values);
  const priceMessage = validation.target === elements.unitPrice ? validation.message : "";
  const manualMessage = isManualReading(state.liveScale) && hasWeight
    ? "El peso manual se usa como neto; no se aplican merma ni tara."
    : "";
  const wasteMessage = manualMessage || (priceMessage ? "" : validation.message);
  elements.priceMode.textContent = selection ? priceModeLabel(selection.price_mode) : "Sin producto";
  elements.priceError.textContent = priceMessage;
  elements.priceError.hidden = !priceMessage;
  elements.unitPrice.setAttribute("aria-invalid", String(Boolean(priceMessage)));
  elements.wasteHint.classList.toggle("is-error", Boolean(!manualMessage && wasteMessage));
  elements.wasteHint.textContent = wasteMessage;
  const line = calculateLine({
    ...values,
    read_weight_kg: hasWeight ? scaleWeight : 0,
    price_mode: selection?.price_mode
  });

  elements.liveWeight.innerHTML = `${hasDisplayedWeight ? formatWeightValue(line.net_weight_kg) : "---"}<small>kg</small>`;
  elements.grossPreview.textContent = isManualReading(state.liveScale) && hasWeight
    ? "No aplica"
    : (hasDisplayedWeight ? formatWeight(scaleWeight) : "--- kg");
  elements.amountPreview.textContent = hasWeight && selection
    ? formatMoney(line.amount, state.catalog.currency)
    : `${currencyLabel(state.catalog.currency)} --`;
  const captureReady = Boolean(
    selection
    && state.liveScale.isCaptureReady
    && !validation.message
    && line.net_weight_kg > 0
    && !state.saving
    && Date.now() >= state.captureBlockedUntil
  );
  elements.captureWeight.disabled = !captureReady;
  publishProductCustomerDisplayState();
}

function renderScale(scaleState = state.scale?.getState?.() || state.liveScale) {
  if (hasTwoScales) {
    renderScaleChoices();
    if (!scaleState.isFresh) scaleState = { ...scaleState, currentWeightKg: null };
  }
  scaleState = effectiveCaptureReading(scaleState);
  state.liveScale = scaleState || {};
  const scaleNumber = productScaleNumber(state.scaleCode);
  elements.captureSource.textContent = hasTwoScales ? (state.pendingManualReading ? " manual" : ` ${scaleNumber}`) : "";
  elements.weightSource.textContent = scaleState.readingSource === "manual"
    ? "Peso neto · Manual"
    : hasTwoScales ? `Neto · Balanza ${scaleNumber}`
    : scaleState.connectionMode === "ble"
      ? "Peso neto · Balanza Bluetooth"
      : scaleState.connectionMode === "serial"
        ? "Peso neto · Balanza serial"
        : "Peso neto · Sin lectura";
  if (state.pendingManualReading) {
    elements.readingState.textContent = "Listo para agregar";
  } else if (hasTwoScales) {
    elements.readingState.textContent = productScaleReadingView(scaleState).status;
  } else if (scaleState.isCaptureReady) {
    elements.readingState.textContent = "Peso estable";
  } else {
    elements.readingState.textContent = scaleState.currentWeightKg > 0
      ? "Estabilizando…"
      : "Esperando peso";
  }
  elements.clearManualWeight.hidden = !state.pendingManualReading;

  if (!hasTwoScales) {
    const status = scaleState.status || "offline";
    elements.scaleStatus.className = `pdd-status-chip is-${status}`;
    elements.scaleStatus.title = scaleState.deviceName || "";
    elements.scaleStatus.querySelector("span").textContent = status === "connected"
      ? `${scaleState.connectionMode === "ble" ? "BLE" : "Serial"} conectada`
      : status === "connecting"
        ? "Conectando balanza…"
        : status === "error" ? "Error de balanza" : "Balanza sin conectar";
  }
  if (elements.scaleDialog.open) renderScaleSettings();
  renderCapturePreview();
}

function renderScaleChoices() {
  let connected = 0;
  state.scales.forEach((scale, index) => {
    const reading = scale.getState();
    const { weight, status } = productScaleReadingView(reading);
    if (reading.isConnected) connected++;
    const choice = elements.scaleChoices[index];
    const settings = elements.scaleSettings[index];
    choice.setAttribute("aria-pressed", String(!state.pendingManualReading && index === state.activeScaleIndex));
    settings.setAttribute("aria-pressed", String(index === state.settingsScaleIndex));
    for (const button of [choice, settings]) {
      button.classList.toggle("is-ready", reading.isFresh);
      button.classList.toggle("is-error", reading.status === "error" || reading.inputStatus === "stale");
      button.querySelector("[data-scale-status]").textContent = status;
      // La venta muestra dos decimales. La configuración conserva la precisión del indicador.
      button.querySelector("[data-scale-weight]").textContent = button === settings
        ? `${weight} kg`
        : reading.isFresh ? formatWeightValue(reading.currentWeightKg) : "—";
    }
  });
  elements.scaleStatus.className = `pdd-status-chip is-${connected ? "connected" : "offline"}`;
  elements.scaleStatus.querySelector("span").textContent = `${connected}/2 en línea`;
}

function renderScaleSettings() {
  const scaleState = state.settingsScale.getState();
  const status = scaleState.status;
  elements.rawReading.textContent = `Trama: ${scaleState.lastRaw || "--"}`;
  elements.scaleDialogStatus.textContent = scaleState.statusMessage || "Balanza sin conexión.";
  elements.scaleDevice.textContent = scaleState.deviceName || "No hay dispositivo seleccionado";
  elements.scaleDialogDot.classList.toggle("is-connected", status === "connected");

  const capabilities = scaleState.capabilities;
  elements.connectBle.disabled = status === "connecting" || !capabilities.bluetooth;
  elements.connectSerial.disabled = status === "connecting" || !capabilities.serial;
  elements.disconnectScale.disabled = status === "connecting" || (!scaleState.autoConnectMode && status === "offline");
}

function renderProductGrid(query = "") {
  const needle = String(query).trim().toLocaleLowerCase("es");
  const products = state.catalog.products.filter((product) => !needle || [
    product.name,
    product.description,
    ...product.variations.map((variation) => variation.name)
  ].some((value) => String(value || "").toLocaleLowerCase("es").includes(needle)));

  if (!products.length) {
    elements.productGrid.innerHTML = '<div class="pdd-empty-dialog"><strong>No encontramos productos</strong><span>Prueba con otro nombre o agrega productos desde la administración del módulo.</span></div>';
    return;
  }

  elements.productGrid.innerHTML = products.map((product) => `
    <button class="pdd-product-option" type="button" data-pdd-product-id="${product.id}">
      ${product.image_url
        ? `<img src="${escapeHtml(product.image_url)}" alt="Imagen de ${escapeHtml(product.name)}" loading="lazy" data-pdd-image-fallback="${escapeHtml(product.name)}">`
        : `<span class="pdd-product-option-placeholder">${escapeHtml(productInitial(product.name))}</span>`}
      <span><b>${escapeHtml(product.name)}</b><small>${product.variations.length} ${product.variations.length === 1 ? "variación" : "variaciones"} · ${escapeHtml(formatMoney(product.price, state.catalog.currency))}</small></span>
    </button>`).join("");
}

function itemDisplayName(item) {
  return item.variation_name || item.product_name;
}

function renderLists() {
  elements.lists.innerHTML = state.drafts.map((draft, index) => {
    const totals = calculateDraft(draft.items);
    const client = clientById(draft.client_id);
    const tableRows = draft.items.length
      ? draft.items.map((item) => {
        const productName = itemDisplayName(item);
        const quantity = String(item.quantity);
        const netWeight = formatWeight(item.net_weight_kg);
        const amount = formatMoney(item.amount, state.catalog.currency);
        const scaleNumber = productScaleNumber(item.weight_source);
        const editLabel = `Editar ${productName}${scaleNumber ? ", balanza " + scaleNumber : ""}, cantidad ${quantity}, peso neto ${netWeight}, importe ${amount}`;

        return `<tr class="pdd-weighing-row">
          <td class="pdd-weighing-product"><button class="pdd-weighing-edit" type="button"${state.saving ? " disabled" : ""} data-pdd-edit-item="${escapeHtml(item.local_id)}" data-pdd-list-index="${index}" aria-label="${escapeHtml(editLabel)}"><span>${scaleNumber ? `<b class="pdd-scale-tag">${scaleNumber}</b>` : ""}${escapeHtml(productName)}</span></button></td>
          <td class="pdd-weighing-quantity">${escapeHtml(quantity)}</td>
          <td class="pdd-weighing-net">${escapeHtml(netWeight)}</td>
          <td class="pdd-weighing-amount">${escapeHtml(amount)}</td>
        </tr>`;
      }).join("")
      : '<tr class="pdd-weighing-empty"><td colspan="4">Vacía</td></tr>';
    const rows = `<table class="pdd-weighing-table">
      <caption class="sr-only">Pesadas de la lista ${index + 1}</caption>
      <colgroup><col><col class="pdd-weighing-quantity-column"><col class="pdd-weighing-net-column"><col class="pdd-weighing-amount-column"></colgroup>
      <thead><tr><th scope="col"><abbr title="Producto">Prod.</abbr></th><th scope="col"><abbr title="Cantidad">Cant.</abbr></th><th scope="col"><abbr title="Peso neto">Neto</abbr></th><th scope="col">Importe</th></tr></thead>
      <tbody>${tableRows}</tbody>
    </table>`;

    return `<article class="pdd-list-card${index === state.activeIndex ? " is-active" : ""}" data-pdd-list-card="${index}">
      <button class="pdd-list-card-head" type="button" aria-pressed="${index === state.activeIndex}"${state.saving ? " disabled" : ""} data-pdd-select-list="${index}">
        <span class="pdd-list-number">${index + 1}</span><span><b>${escapeHtml(client?.name || "Venta al público")}</b><small>${client?.document ? `Doc. ${escapeHtml(client.document)}` : "Cliente opcional"}</small></span><span class="pdd-list-count">${totals.weighings}</span>
      </button>
      <div class="pdd-list-items">${rows}</div>
      <div class="pdd-list-totals"><span>Neto</span><strong>${formatWeight(totals.net_weight_kg)}</strong><span>Total</span><strong class="pdd-list-total-amount">${escapeHtml(formatMoney(totals.amount, state.catalog.currency))}</strong></div>
    </article>`;
  }).join("");
}

function renderActiveSummary() {
  const draft = activeDraft();
  const totals = calculateDraft(draft.items);
  const client = clientById(draft.client_id);
  elements.clientActionLabel.textContent = client ? client.name : "Asignar cliente";
  elements.clientActionDetail.textContent = client?.document || "Venta al público";
  elements.ticketTotal.textContent = formatMoney(totals.amount, state.catalog.currency);
  elements.ticketSummary.textContent = `${totals.weighings} ${totals.weighings === 1 ? "pesada" : "pesadas"} · ${formatWeight(totals.net_weight_kg)} netos`;
  elements.assignClient.disabled = state.saving;
  elements.unitPrice.disabled = state.saving || !currentSelection();
  elements.manualWeight.disabled = state.saving;
  elements.save.disabled = state.saving || !draft.items.length;
  elements.savePrint.disabled = state.saving || !draft.items.length;
  publishProductCustomerDisplayState();
}

function renderAll() {
  renderSelectedProduct();
  renderLists();
  renderActiveSummary();
  renderScale();
}

function selectList(index, scroll = false) {
  if (state.saving) return;
  const next = Number(index);
  if (!Number.isInteger(next) || next < 0 || next >= state.drafts.length) return;
  state.activeIndex = next;
  renderLists();
  renderActiveSummary();
  renderSelectedProduct();
  if (scroll) {
    elements.lists.querySelector(`[data-pdd-list-card="${next}"]`)?.scrollIntoView({ behavior: "smooth", inline: "center", block: "nearest" });
  }
}

function selectProduct(productId) {
  const product = state.catalog.products.find((entry) => entry.id === Number(productId));
  if (!product) return;
  state.selectedProductId = product.id;
  state.selectedVariationId = null;
  resetCaptureQuantity();
  useCatalogWaste();
  useCatalogPrice();
  renderSelectedProduct();
  closeDialog(elements.productDialog);
  setMessage(`${product.name} seleccionado. Captura un peso o ingrésalo manualmente.`);
}

function selectVariation(variationId) {
  const product = selectedProduct();
  if (!product) return;
  const normalized = variationId === "base" ? null : Number(variationId);
  if (normalized !== null && !product.variations.some((variation) => variation.id === normalized)) return;
  state.selectedVariationId = normalized;
  resetCaptureQuantity();
  useCatalogWaste();
  useCatalogPrice();
  renderSelectedProduct();
}

function capturedReadingIds() {
  return new Set(state.drafts.flatMap((draft) => draft.items)
    .filter((item) => item.weight_source === state.scaleCode)
    .map((item) => item.physical_reading_id)
    .filter(Boolean));
}

function addCurrentReading(scaleState = effectiveCaptureReading()) {
  if (Date.now() < state.captureBlockedUntil) return false;
  if (state.saving) {
    setMessage("Espera a que termine el guardado antes de agregar otra pesada.", "error");
    return false;
  }
  const selection = currentSelection();
  if (!selection) {
    setMessage("Primero elige el producto que vas a despachar.", "error");
    openProductDialog();
    return false;
  }

  const weight = Number(scaleState.currentWeightKg);
  if (!scaleState.isCaptureReady || !Number.isFinite(weight) || weight <= 0) {
    setMessage("Espera un peso estable de la balanza o usa el botón Peso manual.", "error");
    return false;
  }
  if (activeDraft().items.length >= 100) {
    setMessage("Esta lista ya alcanzó el máximo de 100 pesadas.", "error");
    return false;
  }

  const isPhysical = ["ble", "serial"].includes(scaleState.readingSource);
  if (isPhysical && scaleState.readingId && capturedReadingIds().has(scaleState.readingId)) {
    setMessage("Esta lectura de la balanza ya fue capturada. Retira el producto y espera una lectura nueva.", "error");
    return false;
  }

  const values = calculationValuesForReading(scaleState);
  const validation = captureValidation(weight, selection, values);
  if (validation.message) {
    validation.target?.focus();
    setMessage(validation.message, "error");
    return false;
  }

  const calculated = calculateLine({
    ...values,
    read_weight_kg: weight,
    unit_price: elements.unitPrice.value,
    price_mode: selection.price_mode
  });
  if (calculated.net_weight_kg <= 0) {
    setMessage("Peso + merma deben superar la tara.", "error");
    return false;
  }
  if (calculated.amount < 0.01) {
    setMessage("El precio y la cantidad o peso neto deben producir un total mínimo de 0.01.", "error");
    return false;
  }

  const item = {
    local_id: createUuid(),
    physical_reading_id: isPhysical ? scaleState.readingId : null,
    product_id: selection.product_id,
    variation_id: selection.variation_id,
    product_name: selection.product_name,
    variation_name: selection.variation_name,
    image_url: selection.image_url,
    catalog_price: selection.price,
    catalog_waste_grams_per_unit: selection.waste_grams_per_unit,
    ...calculated,
    weight_source: isPhysical ? state.scaleCode : "MANUAL",
    weighed_at: isPhysical ? (scaleState.readingAt || new Date().toISOString()) : new Date().toISOString(),
    scale_reading: isPhysical ? {
      raw_frame: String(scaleState.readingRaw || scaleState.lastRaw || "").slice(0, 500) || null,
      connection_mode: scaleState.connectionMode,
      device_name: scaleState.deviceName || null,
      captured_at: scaleState.readingAt || new Date().toISOString()
    } : null
  };

  activeDraft().items.push(item);
  elements.tare.value = "0.000";
  state.numericKeypad?.refreshLabel(elements.tare);
  useCatalogPrice();
  renderWastePresets();
  persistDrafts();
  renderLists();
  renderActiveSummary();
  setMessage(`${itemDisplayName(item)} agregado a la lista ${state.activeIndex + 1}.`, "success");
  if (isPhysical) {
    state.scale.clearReading();
  } else {
    blockCaptureBriefly();
    state.pendingManualReading = null;
    renderScale(state.scale.getState());
  }
  return true;
}

function openProductDialog() {
  elements.productSearch.value = "";
  renderProductGrid();
  openDialog(elements.productDialog, elements.productSearch);
}

function renderClientList(query = "") {
  const clients = searchClients(state.catalog.clients, query).slice(0, 100);
  if (!clients.length) {
    elements.clientList.innerHTML = '<div class="pdd-empty-dialog"><strong>No encontramos clientes</strong><span>Puedes guardar como Venta al público o probar otra búsqueda.</span></div>';
    return;
  }
  elements.clientList.innerHTML = clients.map((client) => `
    <button class="pdd-client-option" type="button" data-pdd-client-id="${client.id}">
      <i>${escapeHtml(productInitial(client.name))}</i><span><b>${escapeHtml(client.name)}</b><small>${escapeHtml([client.document && `Doc. ${client.document}`, client.phone].filter(Boolean).join(" · ") || "Sin documento")}</small></span><em>Elegir</em>
    </button>`).join("");
}

function openClientDialog() {
  elements.clientSearch.value = "";
  renderClientList();
  openDialog(elements.clientDialog, elements.clientSearch);
}

function assignClient(clientId = null) {
  if (state.saving) return;
  activeDraft().client_id = clientId ? Number(clientId) : null;
  persistDrafts();
  renderLists();
  renderActiveSummary();
  closeDialog(elements.clientDialog);
  const client = clientById(clientId);
  setMessage(client ? `Ticket asignado a ${client.name}.` : "El ticket se guardará como Venta al público.", "success");
}

function productForItem(item) {
  return state.catalog.products.find((product) => product.id === Number(item.product_id)) || null;
}

function variationForItem(item, product = productForItem(item)) {
  return product?.variations.find((variation) => variation.id === Number(item.variation_id)) || null;
}

function fillEditProductOptions(selectedId) {
  elements.editProduct.innerHTML = state.catalog.products.map((product) => `<option value="${product.id}"${product.id === Number(selectedId) ? " selected" : ""}>${escapeHtml(product.name)}</option>`).join("");
  fillEditVariationOptions();
}

function fillEditVariationOptions(selectedId = null) {
  const product = state.catalog.products.find((entry) => entry.id === Number(elements.editProduct.value));
  elements.editVariation.innerHTML = `<option value="">Producto base</option>${(product?.variations || []).map((variation) => `<option value="${variation.id}"${variation.id === Number(selectedId) ? " selected" : ""}>${escapeHtml(variation.name)}</option>`).join("")}`;
}

function editingItem() {
  return activeDraft().items.find((item) => item.local_id === state.editingLocalId) || null;
}

function editingWastePerUnit(item = editingItem()) {
  return item?.waste_grams_per_unit
    ?? Math.round((item?.waste_total_grams || 0) / Math.max(1, item?.quantity || 0));
}

function editingWeightValue(item = editingItem()) {
  return resolveWeightInput(elements.editWeight.value, item?.read_weight_kg);
}

function editingWeightSource(item = editingItem()) {
  if (!item) return "MANUAL";
  const editedWeight = roundTo(editingWeightValue(item), 3);
  return roundTo(item.read_weight_kg, 3) === editedWeight
    ? productWeightSource(item.weight_source)
    : "MANUAL";
}

function renderEditCalculation() {
  const item = editingItem();
  const product = state.catalog.products.find((entry) => entry.id === Number(elements.editProduct.value));
  const variation = product?.variations.find((entry) => entry.id === Number(elements.editVariation.value)) || null;
  const selection = effectiveProduct(product, variation);
  const weightSource = editingWeightSource(item);
  const line = calculateLine(calculationInputForWeightSource({
    quantity: elements.editQuantity.value,
    read_weight_kg: editingWeightValue(item),
    waste_grams_per_unit: editingWastePerUnit(item),
    tare_grams: tareKilogramsToGrams(elements.editTare.value),
    unit_price: elements.editPrice.value,
    price_mode: selection?.price_mode,
    weight_source: weightSource
  }));
  const manualNet = weightSource === "MANUAL";
  elements.editTare.disabled = manualNet;
  elements.editCalculated.textContent = `Neto ${formatWeight(line.net_weight_kg)} · ${formatMoney(line.amount, state.catalog.currency)}`;
}

function openEditDialog(localId, listIndex) {
  selectList(listIndex);
  const item = activeDraft().items.find((entry) => entry.local_id === localId);
  if (!item) return;
  state.editingLocalId = item.local_id;
  fillEditProductOptions(item.product_id);
  fillEditVariationOptions(item.variation_id);
  elements.editQuantity.value = String(item.quantity);
  elements.editWeight.value = formatWeightValue(item.read_weight_kg);
  elements.editTare.value = formatTareKilograms(item.tare_grams);
  state.numericKeypad?.refreshLabel(elements.editTare);
  elements.editPrice.value = Number(item.unit_price).toFixed(2);
  state.numericKeypad?.refreshLabel(elements.editPrice);
  const scaleNumber = productScaleNumber(item.weight_source);
  elements.editSource.textContent = productWeightSource(item.weight_source) !== "MANUAL"
    ? `Origen: balanza ${scaleNumber ? scaleNumber + " · " : ""}${item.scale_reading?.device_name || "conectada"}`
    : "Origen: peso manual";
  renderEditCalculation();
  openDialog(elements.editDialog, elements.editQuantity);
}

function changeEditingProduct(useCatalogDefaults = true) {
  const item = editingItem();
  const product = state.catalog.products.find((entry) => entry.id === Number(elements.editProduct.value));
  const variation = product?.variations.find((entry) => entry.id === Number(elements.editVariation.value)) || null;
  const selection = effectiveProduct(product, variation);
  elements.editQuantity.value = "0";
  if (selection && useCatalogDefaults) {
    elements.editPrice.value = Number(selection.price).toFixed(2);
    state.numericKeypad?.refreshLabel(elements.editPrice);
  } else if (!selection && item) {
    elements.editPrice.value = Number(item.unit_price).toFixed(2);
    state.numericKeypad?.refreshLabel(elements.editPrice);
  }
  renderEditCalculation();
}

function saveEditingItem(event) {
  event.preventDefault();
  if (state.saving) return;
  const item = editingItem();
  if (!item) return;
  const priceError = validateUnitPrice(elements.editPrice.value, PRODUCT_DISPATCH_MAX_UNIT_PRICE);
  if (priceError) {
    elements.editPrice.focus();
    setMessage(priceError, "error");
    return;
  }
  if (!elements.editForm.reportValidity()) return;
  const readWeight = editingWeightValue(item);
  if (!Number.isFinite(readWeight) || readWeight <= 0 || readWeight > 999999999.999) {
    elements.editWeight.focus();
    setMessage("Ingresa un peso válido mayor que cero y dentro del límite permitido.", "error");
    return;
  }
  const product = state.catalog.products.find((entry) => entry.id === Number(elements.editProduct.value));
  const variation = product?.variations.find((entry) => entry.id === Number(elements.editVariation.value)) || null;
  const selection = effectiveProduct(product, variation);
  if (!selection) return;
  const nextWeightSource = editingWeightSource(item);
  const tareGrams = tareKilogramsToGrams(elements.editTare.value);
  if (nextWeightSource !== "MANUAL"
    && (!Number.isSafeInteger(tareGrams) || tareGrams < 0 || tareGrams > Number(elements.editTare.max) * 1000)) {
    elements.editTare.focus();
    setMessage("Ingresa una tara válida en kg, con hasta 3 decimales.", "error");
    return;
  }
  const calculated = calculateLine(calculationInputForWeightSource({
    quantity: elements.editQuantity.value,
    read_weight_kg: readWeight,
    waste_grams_per_unit: editingWastePerUnit(item),
    tare_grams: tareGrams,
    unit_price: elements.editPrice.value,
    price_mode: selection.price_mode,
    weight_source: nextWeightSource
  }));
  if (calculated.waste_total_grams > PRODUCT_DISPATCH_MAX_WASTE_TOTAL_GRAMS) {
    elements.editQuantity.focus();
    setMessage("Merma total supera el máximo.", "error");
    return;
  }
  if (calculated.tare_grams >= Math.round(calculated.read_weight_kg * 1000) + calculated.waste_total_grams) {
    elements.editTare.focus();
    setMessage("Peso + merma deben superar la tara.", "error");
    return;
  }
  if (calculated.net_weight_kg <= 0) {
    setMessage("Peso + merma deben superar la tara.", "error");
    return;
  }
  if (calculated.amount < 0.01) {
    setMessage("La pesada editada debe producir un total mínimo de 0.01.", "error");
    return;
  }

  const weightChanged = nextWeightSource === "MANUAL" && item.weight_source !== "MANUAL";
  Object.assign(item, {
    product_id: selection.product_id,
    variation_id: selection.variation_id,
    product_name: selection.product_name,
    variation_name: selection.variation_name,
    image_url: selection.image_url,
    catalog_price: selection.price,
    catalog_waste_grams_per_unit: selection.waste_grams_per_unit,
    ...calculated,
    weight_source: nextWeightSource,
    scale_reading: weightChanged ? null : item.scale_reading,
    physical_reading_id: weightChanged ? null : item.physical_reading_id
  });
  persistDrafts();
  renderLists();
  renderActiveSummary();
  closeDialog(elements.editDialog);
  setMessage("Pesada actualizada correctamente.", "success");
}

function deleteEditingItem() {
  if (state.saving) return;
  const item = editingItem();
  if (!item) return;
  activeDraft().items = activeDraft().items.filter((entry) => entry.local_id !== item.local_id);
  state.editingLocalId = null;
  persistDrafts();
  renderLists();
  renderActiveSummary();
  closeDialog(elements.editDialog);
  setMessage("La pesada se quitó del borrador.", "success");
}

function showTicketToast(ticket, printed, printError = null) {
  state.pendingPrintTicket = printError ? ticket : null;
  elements.lastTicket.hidden = false;
  elements.lastTicketTitle.textContent = printError
    ? "Ticket guardado; impresión pendiente"
    : printed
      ? "Ticket guardado y enviado a impresión"
      : "Ticket guardado sin imprimir";
  elements.lastTicketDetail.textContent = `${ticket?.code || ticket?.codigo || "Ticket confirmado"}${printError ? ` · ${printError}` : ""}`;
  elements.retryPrint.hidden = !printError;
}

function productCustomerDisplayPrintOptions() {
  const job = Symbol("product-dispatch-print");
  return {
    focus: false,
    onBeforePrint() {
      productCustomerDisplayPrintJobs.set(job, Date.now() + PRODUCT_DISPATCH_CUSTOMER_DISPLAY_PRINT_TTL_MS);
      publishProductCustomerDisplayState(true);
    },
    onAfterPrint() {
      productCustomerDisplayPrintJobs.delete(job);
      publishProductCustomerDisplayState(true);
    }
  };
}

async function saveActiveDraft(shouldPrint = false) {
  const draft = activeDraft();
  if (!draft.items.length || state.saving || !ownsDispatchStation()) return;
  const finishedIndex = state.activeIndex;
  const finishedDraftId = draft.id;
  const payload = buildTicketPayload(draft);

  state.saving = true;
  renderActiveSummary();
  renderScale();
  setMessage("Guardando el ticket y sus pesadas…");
  try {
    const response = await apiRequest(`${apiBase}/tickets`, {
      method: "POST",
      body: JSON.stringify(payload)
    });
    const ticket = response?.data?.ticket || response?.data || response?.ticket || response;
    if (!ownsDispatchStation()) return;
    if (ticket?.draft_id !== finishedDraftId || ticket?.station !== stationNumber) {
      throw new Error("La respuesta no corresponde a esta lista y puesto. Revisa los tickets antes de reintentar.");
    }
    if (state.drafts[finishedIndex]?.id === finishedDraftId) {
      state.drafts[finishedIndex] = createEmptyDraft(finishedIndex + 1);
    }
    persistDrafts();
    renderLists();
    renderActiveSummary();
    setMessage(`Ticket ${ticket?.code || ticket?.codigo || "confirmado"} guardado correctamente.`, "success");

    if (shouldPrint) {
      try {
        printProductDispatchTicket(ticket, {
          ...productCustomerDisplayPrintOptions(),
          currency: state.catalog.currency,
          productTicketTitle: state.catalog.product_ticket_title,
          ticketMessage: state.catalog.ticket_message,
          timezone: state.catalog.branch?.timezone,
          logoView: stationNumber === 2 ? "despacho_2" : "despacho_1",
          onSuccess: () => showTicketToast(ticket, true),
          onError: (error) => {
            showTicketToast(ticket, false, errorMessage(error));
            setMessage("El ticket se guardó. La impresión puede reintentarse sin volver a guardar.", "error");
          }
        });
      } catch (error) {
        showTicketToast(ticket, false, errorMessage(error));
        setMessage("El ticket se guardó. La impresión puede reintentarse sin volver a guardar.", "error");
      }
    } else {
      showTicketToast(ticket, false);
    }
  } catch (error) {
    setMessage(errorMessage(error), "error");
  } finally {
    state.saving = false;
    renderLists();
    renderActiveSummary();
    renderScale();
  }
}

function retryPrint() {
  if (!state.pendingPrintTicket) return;
  const ticket = state.pendingPrintTicket;
  try {
    printProductDispatchTicket(ticket, {
      ...productCustomerDisplayPrintOptions(),
      currency: state.catalog.currency,
      productTicketTitle: state.catalog.product_ticket_title,
      ticketMessage: state.catalog.ticket_message,
      timezone: state.catalog.branch?.timezone,
      logoView: stationNumber === 2 ? "despacho_2" : "despacho_1",
      onSuccess: () => {
        state.pendingPrintTicket = null;
        showTicketToast(ticket, true);
        setMessage("La impresión se abrió correctamente.", "success");
      },
      onError: (error) => showTicketToast(ticket, false, errorMessage(error))
    });
  } catch (error) {
    showTicketToast(ticket, false, errorMessage(error));
  }
}

function serialOptions() {
  return {
    baudRate: Number(elements.baudRate.value),
    dataBits: Number(elements.dataBits.value),
    stopBits: Number(elements.stopBits.value),
    parity: elements.parity.value,
    flowControl: "none"
  };
}

function fillSerialOptions() {
  const options = state.settingsScale.getState().serialOptions || {};
  elements.baudRate.value = String(options.baudRate || 9600);
  elements.dataBits.value = String(options.dataBits || 8);
  elements.stopBits.value = String(options.stopBits || 1);
  elements.parity.value = options.parity || "none";
}

function selectSettingsScale(index) {
  state.settingsScaleIndex = index;
  fillSerialOptions();
  renderScaleSettings();
  elements.scaleMessage.classList.remove("is-error");
  if (hasTwoScales) {
    renderScaleChoices();
    const scaleNumber = productScaleNumber(stationScope.scaleCodes[index]);
    elements.configScaleHint.textContent = `Configurando balanza ${scaleNumber}. Elige un dispositivo distinto para cada balanza.`;
    elements.scaleMessage.textContent = "Si los puertos son idénticos, vuelve a elegirlos manualmente al reconectar.";
    elements.disconnectScale.textContent = `Desconectar y olvidar ${scaleNumber}`;
  } else {
    elements.scaleMessage.textContent = "Elige tu dispositivo. Intentaremos restaurar la conexión automáticamente.";
  }
}

async function changeScaleConnection(mode) {
  const scale = state.settingsScale;
  elements.scaleMessage.classList.remove("is-error");
  elements.scaleMessage.textContent = mode === "disconnect" ? "Desconectando…" : "Elige el dispositivo en el navegador…";
  try {
    if (mode === "disconnect") {
      await scale.disconnect({ forget: true });
    } else if (mode === "ble") {
      await scale.connectBle();
    } else {
      const options = serialOptions();
      scale.configureSerial(options);
      await scale.connectSerial({ serialOptions: options });
    }
    if (scale !== state.settingsScale) return;
    elements.scaleMessage.textContent = mode === "disconnect"
      ? "Se olvidó la conexión de esta balanza."
      : scale.getState().isConnected ? "Balanza conectada." : "";
  } catch (error) {
    if (scale !== state.settingsScale) return;
    elements.scaleMessage.classList.add("is-error");
    elements.scaleMessage.textContent = errorMessage(error);
  }
}

async function restoreScale() {
  await Promise.allSettled(state.scales
    .filter(scale => scale.getState().autoConnectMode)
    .map(scale => scale.restoreAuthorizedConnection()));
}

function quickProductSettingVisual(product) {
  return product.image_url
    ? `<img src="${escapeHtml(product.image_url)}" alt="" loading="lazy" data-pdd-quick-setting-image-fallback="${escapeHtml(product.name)}">`
    : `<span class="pdd-quick-product-setting-placeholder" aria-hidden="true">${escapeHtml(productInitial(product.name))}</span>`;
}

function renderQuickProductSettings(query = elements.quickProductSearch.value) {
  const selectedProducts = state.quickProductSelection
    .map((id) => state.catalog.products.find((product) => Number(product.id) === Number(id)))
    .filter(Boolean);
  const selectedIds = new Set(selectedProducts.map((product) => Number(product.id)));
  const selectedCards = selectedProducts.map((product, index) => `
    <button type="button" data-pdd-quick-setting-remove="${product.id}" aria-label="Quitar ${escapeHtml(product.name)} del puesto ${index + 1}">
      <i>${index + 1}</i><span>${quickProductSettingVisual(product)}</span><b title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</b>
    </button>`);

  while (selectedCards.length < 4) {
    selectedCards.push(`<span class="is-empty"><i>${selectedCards.length + 1}</i><b>Libre</b></span>`);
  }

  elements.quickProductSelection.innerHTML = selectedCards.join("");
  elements.quickProductCount.textContent = `${selectedProducts.length}/4`;
  elements.saveQuickProducts.disabled = state.quickProductSaving || selectedProducts.length !== 4;

  const needle = String(query || "").trim().toLocaleLowerCase("es");
  const products = state.catalog.products.filter((product) => !needle || [
    product.name,
    product.description
  ].some((value) => String(value || "").toLocaleLowerCase("es").includes(needle)));

  if (!products.length) {
    elements.quickProductResults.innerHTML = '<span class="pdd-quick-product-results-empty">Sin resultados</span>';
    return;
  }

  elements.quickProductResults.innerHTML = products.map((product) => {
    const selectedIndex = state.quickProductSelection.findIndex((id) => Number(id) === Number(product.id));
    const selected = selectedIds.has(Number(product.id));
    return `<button class="${selected ? "is-selected" : ""}" type="button" data-pdd-quick-setting-product="${product.id}" aria-pressed="${selected}">
      <span>${quickProductSettingVisual(product)}</span><b title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</b><i>${selected ? selectedIndex + 1 : "+"}</i>
    </button>`;
  }).join("");
}

function resetQuickProductSettings() {
  state.quickProductSelection = normalizeQuickProductIds(
    state.catalog.quick_product_ids,
    state.catalog.products
  );
  elements.quickProductSearch.value = "";
  elements.quickProductStatus.textContent = state.catalog.products.length < 4
    ? `Solo hay ${state.catalog.products.length} productos activos.`
    : "";
  renderQuickProductSettings();
}

function toggleQuickProductSetting(productId) {
  const id = Number(productId);
  if (!state.catalog.products.some((product) => Number(product.id) === id)) return;
  const selectedIndex = state.quickProductSelection.findIndex((selectedId) => Number(selectedId) === id);

  if (selectedIndex >= 0) {
    state.quickProductSelection.splice(selectedIndex, 1);
  } else if (state.quickProductSelection.length < 4) {
    state.quickProductSelection.push(id);
  } else {
    elements.quickProductStatus.textContent = "Quita uno para cambiarlo.";
    return;
  }

  elements.quickProductStatus.textContent = state.catalog.products.length < 4
    ? `Solo hay ${state.catalog.products.length} productos activos.`
    : "";
  renderQuickProductSettings();
}

async function saveQuickProducts(event) {
  event.preventDefault();
  if (state.quickProductSaving) return;
  if (state.quickProductSelection.length !== 4) {
    elements.quickProductStatus.textContent = "Elige 4 productos.";
    renderQuickProductSettings();
    return;
  }

  const proposed = [...state.quickProductSelection];
  state.quickProductSaving = true;
  elements.quickProductStatus.textContent = "Guardando…";
  renderQuickProductSettings();
  try {
    const response = await apiRequest(`${apiBase}/configuracion`, {
      method: "PUT",
      body: JSON.stringify({ quick_product_ids: proposed })
    });
    state.catalog.quick_product_ids = normalizeQuickProductIds(
      response?.data?.quick_product_ids ?? response?.quick_product_ids ?? proposed,
      state.catalog.products
    );
    state.quickProductSelection = [...state.catalog.quick_product_ids];
    renderQuickProducts();
    elements.quickProductStatus.textContent = "Guardado";
  } catch (error) {
    elements.quickProductStatus.textContent = errorMessage(error);
  } finally {
    state.quickProductSaving = false;
    renderQuickProductSettings();
  }
}

function renderWastePresetSettings() {
  state.catalog.waste_presets.forEach((preset, index) => {
    elements.wastePresetInputs[index].value = String(preset);
  });
}

async function saveWastePresets(event) {
  event.preventDefault();
  if (state.wastePresetSaving || !elements.wastePresetForm.reportValidity()) return;
  const proposed = elements.wastePresetInputs.map((input) => Number(input.value));
  if (proposed.some((value) => !Number.isSafeInteger(value) || value < 0 || value > 1_000_000)) {
    elements.wastePresetStatus.textContent = "Revisa los valores.";
    return;
  }

  state.wastePresetSaving = true;
  elements.saveWastePresets.disabled = true;
  elements.wastePresetStatus.textContent = "Guardando…";
  try {
    const response = await apiRequest(`${apiBase}/configuracion`, {
      method: "PUT",
      body: JSON.stringify({ waste_presets: proposed })
    });
    state.catalog.waste_presets = normalizeWastePresets(
      response?.data?.waste_presets ?? response?.waste_presets ?? proposed
    );
    renderWastePresetSettings();
    renderWastePresets();
    elements.wastePresetStatus.textContent = "Guardado";
  } catch (error) {
    elements.wastePresetStatus.textContent = errorMessage(error);
  } finally {
    state.wastePresetSaving = false;
    elements.saveWastePresets.disabled = false;
  }
}

function renderCustomerDisplayTitleSetting() {
  elements.customerDisplayTitle.value = state.catalog.customer_display_title;
}

function renderCustomerDisplayImageSetting(source = state.catalog.customer_display_image_url) {
  if (!elements.customerDisplayImagePreview) return;

  const imageSource = String(source || "").trim();
  const image = elements.customerDisplayImagePreview;
  image.onload = null;
  image.onerror = null;

  if (!imageSource) {
    image.hidden = true;
    image.removeAttribute("src");
    elements.customerDisplayImageFallback.hidden = false;
    elements.removeCustomerDisplayImage.hidden = true;
    return;
  }

  elements.removeCustomerDisplayImage.hidden = !state.catalog.customer_display_image_url;
  image.hidden = true;
  elements.customerDisplayImageFallback.hidden = false;
  image.onload = () => {
    image.hidden = false;
    elements.customerDisplayImageFallback.hidden = true;
  };
  image.onerror = () => {
    image.hidden = true;
    elements.customerDisplayImageFallback.hidden = false;
  };
  image.src = imageSource;
}

function resetCustomerDisplayImageSelection() {
  if (customerDisplayImagePreviewObjectUrl) {
    URL.revokeObjectURL(customerDisplayImagePreviewObjectUrl);
    customerDisplayImagePreviewObjectUrl = null;
  }
  elements.customerDisplayImage.value = "";
}

function handleCustomerDisplayImageSelection() {
  const imageFile = elements.customerDisplayImage.files?.[0];
  if (!imageFile) {
    renderCustomerDisplayImageSetting();
    return;
  }

  if (customerDisplayImagePreviewObjectUrl) {
    URL.revokeObjectURL(customerDisplayImagePreviewObjectUrl);
  }
  customerDisplayImagePreviewObjectUrl = URL.createObjectURL(imageFile);
  renderCustomerDisplayImageSetting(customerDisplayImagePreviewObjectUrl);
  elements.customerDisplayImageStatus.textContent = "Previsualización lista. Guarda para mostrarla al cliente.";
}

async function saveCustomerDisplayImage(event) {
  event.preventDefault();
  if (state.customerDisplayImageSaving) return;

  const imageFile = elements.customerDisplayImage.files?.[0];
  if (!imageFile) {
    elements.customerDisplayImageStatus.textContent = "Selecciona una imagen primero.";
    return;
  }

  state.customerDisplayImageSaving = true;
  elements.saveCustomerDisplayImage.disabled = true;
  elements.removeCustomerDisplayImage.disabled = true;
  elements.customerDisplayImage.disabled = true;
  elements.customerDisplayImageStatus.textContent = "Guardando imagen…";

  try {
    const body = new FormData();
    body.append("image", imageFile);
    const response = await apiRequest(`${apiBase}/configuracion/imagen-pantalla-cliente`, {
      method: "POST",
      body
    });
    state.catalog.customer_display_image_url = String(
      response?.data?.customer_display_image_url || ""
    );
    resetCustomerDisplayImageSelection();
    renderCustomerDisplayImageSetting();
    publishProductCustomerDisplayState(true);
    elements.customerDisplayImageStatus.textContent = "Imagen guardada.";
  } catch (error) {
    elements.customerDisplayImageStatus.textContent = errorMessage(error);
  } finally {
    state.customerDisplayImageSaving = false;
    elements.saveCustomerDisplayImage.disabled = false;
    elements.removeCustomerDisplayImage.disabled = false;
    elements.customerDisplayImage.disabled = false;
  }
}

async function removeCustomerDisplayImage() {
  if (state.customerDisplayImageSaving || !state.catalog.customer_display_image_url) return;

  state.customerDisplayImageSaving = true;
  elements.saveCustomerDisplayImage.disabled = true;
  elements.removeCustomerDisplayImage.disabled = true;
  elements.customerDisplayImage.disabled = true;
  elements.customerDisplayImageStatus.textContent = "Quitando imagen…";

  try {
    const body = new FormData();
    body.append("remove_image", "1");
    const response = await apiRequest(`${apiBase}/configuracion/imagen-pantalla-cliente`, {
      method: "POST",
      body
    });
    state.catalog.customer_display_image_url = String(
      response?.data?.customer_display_image_url || ""
    );
    resetCustomerDisplayImageSelection();
    renderCustomerDisplayImageSetting();
    publishProductCustomerDisplayState(true);
    elements.customerDisplayImageStatus.textContent = "Imagen quitada. Se mostrará DP en la pantalla cliente.";
  } catch (error) {
    elements.customerDisplayImageStatus.textContent = errorMessage(error);
  } finally {
    state.customerDisplayImageSaving = false;
    elements.saveCustomerDisplayImage.disabled = false;
    elements.removeCustomerDisplayImage.disabled = false;
    elements.customerDisplayImage.disabled = false;
  }
}

async function saveCustomerDisplayTitle(event) {
  event.preventDefault();
  if (
    state.customerDisplayTitleSaving
    || !elements.customerDisplayTitleForm.reportValidity()
  ) return;

  const proposed = elements.customerDisplayTitle.value.trim();
  if (!proposed || proposed.length > 120) {
    elements.customerDisplayTitleStatus.textContent = "Revisa el título.";
    return;
  }

  state.customerDisplayTitleSaving = true;
  elements.saveCustomerDisplayTitle.disabled = true;
  elements.customerDisplayTitleStatus.textContent = "Guardando…";
  try {
    const response = await apiRequest(`${apiBase}/configuracion`, {
      method: "PUT",
      body: JSON.stringify({ customer_display_title: proposed })
    });
    state.catalog.customer_display_title = String(
      response?.data?.customer_display_title
      ?? response?.customer_display_title
      ?? proposed
    ).trim().slice(0, 120) || "Despacho de productos";
    renderCustomerDisplayTitleSetting();
    publishProductCustomerDisplayState(true);
    elements.customerDisplayTitleStatus.textContent = "Guardado";
  } catch (error) {
    elements.customerDisplayTitleStatus.textContent = errorMessage(error);
  } finally {
    state.customerDisplayTitleSaving = false;
    elements.saveCustomerDisplayTitle.disabled = false;
  }
}

async function loadCatalog() {
  state.loading = true;
  setMessage("Cargando productos, clientes y configuración de la sucursal…");
  try {
    const response = await apiRequest(`${apiBase}/catalogo`);
    const catalog = normalizeCatalog(response);
    if (stationScope.scaleCodes.some((code, index) => catalog.scales[index]?.code !== code)) {
      throw new Error("La balanza del catálogo no corresponde a este puesto. Vuelve a abrir el despacho.");
    }
    state.catalog = catalog;
    renderWastePresetSettings();
    initializeDraftStorage();
    elements.branchName.textContent = state.catalog.branch?.name || state.catalog.branch?.nombre || "Sucursal actual";
    configureProductScaleForCurrentBranch();
    elements.openScaleSettings.disabled = false;
    state.loading = false;
    initializeProductCustomerDisplaySync();
    renderAll();
    setMessage("Estación lista. Elige un producto y captura el peso; cada lista se conserva automáticamente.", "success");
    void restoreScale();
  } catch (error) {
    state.loading = false;
    renderAll();
    setMessage(errorMessage(error), "error");
  }
}

function createProductScaleController(index) {
  let lastReading;
  function renderReading() {
    if (index === state.activeScaleIndex) {
      renderScale();
    } else {
      renderScaleChoices();
      if (elements.scaleDialog.open && index === state.settingsScaleIndex) renderScaleSettings();
    }
  }
  return new RetailScaleController({
    storageKey: stationScope.scaleKey("pending", index),
    onReading({ state: reading }) {
      // Una balanza puede enviar decenas de tramas iguales por segundo.
      // La captura siempre consulta el controlador, incluso si no cambia la vista.
      const previous = lastReading;
      lastReading = reading;
      if (previous && previous.readingId === reading.readingId
        && previous.currentWeightKg === reading.currentWeightKg
        && previous.inputStatus === reading.inputStatus && previous.isFresh === reading.isFresh) return;
      renderReading();
    },
    onStatus: renderReading,
    onRaw(payload) {
      if (elements.scaleDialog.open && index === state.settingsScaleIndex) {
        elements.rawReading.textContent = `Trama: ${payload?.raw || "--"}`;
      }
    }
  });
}

function configureProductScaleForCurrentBranch() {
  const branchId = state.catalog.branch?.id || "default";
  const keys = (station.dataset.dual === "1" ? [1, 2] : [1]).flatMap(number => {
    const scope = productDispatchStation(number);
    return scope.scaleCodes.map((_, index) => scope.scaleKey(branchId, index));
  });
  state.scales.forEach((scale, index) => {
    const key = stationScope.scaleKey(branchId, index);
    scale.setStorageKey(key, {
      pairedStorageKeys: keys.filter(other => other !== key),
      reload: true,
      persistCurrent: false
    });
    const config = state.catalog.scales[index]?.configuration;
    if (!scale.getState().autoConnectMode && config) scale.configureSerial(config);
  });
  fillSerialOptions();
}

function initializeScales() {
  state.scales = stationScope.scaleCodes.map((_, index) => createProductScaleController(index));
}

initializeScales();

state.numericKeypad = bindProductDispatchNumericKeypad({
  inputs: [
    { input: elements.quantity, maxLength: 6 },
    { input: elements.wastePerUnit, maxLength: 7 },
    { input: elements.tare, mode: "decimal", decimalPlaces: 3, maxLength: 7 },
    { input: elements.editTare, mode: "decimal", decimalPlaces: 3, maxLength: 7 },
    { input: elements.manualInput, mode: "decimal", decimalPlaces: 2, maxLength: 9, valueName: "peso", valueArticle: "un", onCommit: setPendingManualWeight },
    { input: elements.unitPrice, mode: "decimal", decimalPlaces: 2, maxLength: 10, valueName: "precio", valueArticle: "un" },
    { input: elements.editPrice, mode: "decimal", decimalPlaces: 2, maxLength: 10, valueName: "precio", valueArticle: "un" }
  ]
});

elements.productMedia.addEventListener("click", openProductDialog);
elements.quickAllProducts.addEventListener("click", openProductDialog);
elements.quickProducts.addEventListener("click", (event) => {
  const option = event.target.closest("[data-pdd-quick-product-id]");
  if (option) selectProduct(option.dataset.pddQuickProductId);
});
elements.productSearch.addEventListener("input", () => renderProductGrid(elements.productSearch.value));
elements.productGrid.addEventListener("click", (event) => {
  const option = event.target.closest("[data-pdd-product-id]");
  if (option) selectProduct(option.dataset.pddProductId);
});
elements.variations.addEventListener("click", (event) => {
  const option = event.target.closest("[data-pdd-variation-id]");
  if (option) selectVariation(option.dataset.pddVariationId);
});
document.addEventListener("error", (event) => {
  const image = event.target;
  if (!(image instanceof HTMLImageElement)) return;
  if (image.dataset.pddQuickSettingImageFallback) {
    const fallback = document.createElement("span");
    fallback.className = "pdd-quick-product-setting-placeholder";
    fallback.setAttribute("aria-hidden", "true");
    fallback.textContent = productInitial(image.dataset.pddQuickSettingImageFallback);
    image.replaceWith(fallback);
    return;
  }
  if (image.dataset.pddQuickImageFallback) {
    const fallback = document.createElement("span");
    fallback.className = "pdd-quick-product-placeholder";
    fallback.setAttribute("aria-hidden", "true");
    fallback.textContent = productInitial(image.dataset.pddQuickImageFallback);
    image.replaceWith(fallback);
    return;
  }
  if (!image.dataset.pddImageFallback) return;
  const name = image.dataset.pddImageFallback;
  if (image.closest(".pdd-product-option")) {
    const fallback = document.createElement("span");
    fallback.className = "pdd-product-option-placeholder";
    fallback.textContent = productInitial(name);
    image.replaceWith(fallback);
    return;
  }
  if (image.closest(".pdd-variation-option")) {
    const fallback = document.createElement("i");
    fallback.textContent = productInitial(name);
    image.replaceWith(fallback);
    return;
  }
  const fallback = document.createElement("span");
  fallback.className = "pdd-media-placeholder has-name";
  const initial = document.createElement("b");
  initial.textContent = productInitial(name);
  const label = document.createElement("small");
  label.textContent = name;
  fallback.append(initial, label);
  image.replaceWith(fallback);
}, true);
document.addEventListener("click", (event) => {
  const close = event.target.closest("[data-pdd-close]");
  if (close) closeDialog(document.querySelector(`#${CSS.escape(close.dataset.pddClose)}`));
});
elements.quantity.addEventListener("input", () => {
  renderWastePresets();
  renderCapturePreview();
});
elements.quantity.addEventListener("change", () => {
  const quantity = Number(elements.quantity.value);
  elements.quantity.value = String(Math.max(0, Math.min(
    100000,
    Math.round(Number.isFinite(quantity) ? quantity : 0)
  )));
  state.numericKeypad?.refreshLabel(elements.quantity);
  renderWastePresets();
  renderCapturePreview();
});
elements.unitPrice.addEventListener("input", renderCapturePreview);
elements.unitPrice.addEventListener("change", () => {
  const error = validateUnitPrice(elements.unitPrice.value, PRODUCT_DISPATCH_MAX_UNIT_PRICE);
  if (!error) elements.unitPrice.value = captureUnitPrice().toFixed(2);
  state.numericKeypad?.refreshLabel(elements.unitPrice);
  renderCapturePreview();
});
elements.wastePerUnit.addEventListener("input", () => {
  renderWastePresets();
  renderCapturePreview();
});
elements.wastePerUnit.addEventListener("change", () => {
  setWastePerUnit(elements.wastePerUnit.value);
  renderCapturePreview();
});
elements.tare.addEventListener("input", renderCapturePreview);
elements.tare.addEventListener("change", () => {
  const grams = tareKilogramsToGrams(elements.tare.value);
  if (Number.isSafeInteger(grams)) elements.tare.value = formatTareKilograms(grams);
  state.numericKeypad?.refreshLabel(elements.tare);
  renderCapturePreview();
});
elements.wastePresets.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pdd-waste-preset]");
  if (!button) return;
  const preset = state.catalog.waste_presets[Number(button.dataset.pddWastePreset)];
  if (Number.isSafeInteger(preset)) {
    setWastePerUnit(preset);
    renderCapturePreview();
  }
});
elements.captureWeight.addEventListener("click", () => addCurrentReading());
elements.manualWeight.addEventListener("click", () => {
  if (!currentSelection()) {
    setMessage("Primero elige un producto antes de ingresar el peso.", "error");
    openProductDialog();
    return;
  }
  elements.manualInput.value = state.pendingManualReading
    ? formatWeightValue(state.pendingManualReading.currentWeightKg)
    : "";
  elements.manualWeight.setAttribute("aria-expanded", "true");
  state.numericKeypad.open(elements.manualInput);
});
elements.numericKeypad.addEventListener("close", () => {
  elements.manualWeight.setAttribute("aria-expanded", "false");
});

elements.clearManualWeight.addEventListener("click", () => {
  if (!state.pendingManualReading) return;
  state.pendingManualReading = null;
  renderScale(state.scale.getState());
  setMessage("Se quitó el peso manual. La pantalla vuelve a mostrar la lectura de la balanza.");
});
elements.lists.addEventListener("click", (event) => {
  const edit = event.target.closest("[data-pdd-edit-item]");
  if (edit) {
    openEditDialog(edit.dataset.pddEditItem, edit.dataset.pddListIndex);
    return;
  }
  const list = event.target.closest("[data-pdd-select-list]");
  if (list) selectList(list.dataset.pddSelectList);
});
elements.assignClient.addEventListener("click", openClientDialog);
elements.clientSearch.addEventListener("input", () => renderClientList(elements.clientSearch.value));
elements.clientList.addEventListener("click", (event) => {
  const client = event.target.closest("[data-pdd-client-id]");
  if (client) assignClient(client.dataset.pddClientId);
});
elements.publicSale.addEventListener("click", () => assignClient(null));
elements.editProduct.addEventListener("change", () => {
  fillEditVariationOptions();
  changeEditingProduct(true);
});
elements.editVariation.addEventListener("change", () => changeEditingProduct(true));
[elements.editQuantity, elements.editWeight, elements.editTare, elements.editPrice].forEach((input) => input.addEventListener("input", renderEditCalculation));
elements.editForm.addEventListener("submit", saveEditingItem);
elements.deleteWeighing.addEventListener("click", deleteEditingItem);
elements.save.addEventListener("click", () => void saveActiveDraft(false));
elements.savePrint.addEventListener("click", () => void saveActiveDraft(true));
elements.retryPrint.addEventListener("click", retryPrint);
elements.dismissTicket.addEventListener("click", () => { elements.lastTicket.hidden = true; });
elements.scaleChoices.forEach((button, index) => {
  button.addEventListener("click", () => {
    if (state.saving) return;
    state.pendingManualReading = null;
    state.activeScaleIndex = index;
    renderScale();
    const scaleNumber = productScaleNumber(state.scaleCode);
    setMessage(state.scale.getState().isConnected
      ? `Balanza ${scaleNumber} seleccionada para capturar.`
      : `Balanza ${scaleNumber} seleccionada. Abre Balanzas para conectarla.`);
  });
});
elements.scaleSettings.forEach((button, index) => {
  button.addEventListener("click", () => selectSettingsScale(index));
});
elements.openScaleSettings.addEventListener("click", () => {
  selectSettingsScale(state.activeScaleIndex);
  openDialog(elements.scaleDialog);
});
elements.openCustomerDisplay?.addEventListener("click", openProductCustomerDisplay);
elements.toggleCustomerDisplayPrices?.addEventListener("click", toggleCustomerDisplayProductPrice);
renderCustomerDisplayPriceToggle();
elements.openViewSettings.addEventListener("click", () => {
  if (!elements.typographyPanel.hidden) closeTypographyPanel();
  renderAppScale();
  resetQuickProductSettings();
  renderWastePresetSettings();
  renderCustomerDisplayTitleSetting();
  renderCustomerDisplayImageSetting();
  elements.wastePresetStatus.textContent = "";
  elements.customerDisplayTitleStatus.textContent = "";
  if (elements.customerDisplayImageStatus) elements.customerDisplayImageStatus.textContent = "";
  openDialog(elements.viewDialog, state.appScale === APP_SCALE_LEVELS.at(-1) ? elements.zoomOut : elements.zoomIn);
});
elements.quickProductForm.addEventListener("submit", saveQuickProducts);
elements.quickProductSearch.addEventListener("input", () => renderQuickProductSettings(elements.quickProductSearch.value));
elements.quickProductSelection.addEventListener("click", (event) => {
  const remove = event.target.closest("[data-pdd-quick-setting-remove]");
  if (remove) toggleQuickProductSetting(remove.dataset.pddQuickSettingRemove);
});
elements.quickProductResults.addEventListener("click", (event) => {
  const product = event.target.closest("[data-pdd-quick-setting-product]");
  if (product) toggleQuickProductSetting(product.dataset.pddQuickSettingProduct);
});
elements.wastePresetForm.addEventListener("submit", saveWastePresets);
elements.customerDisplayTitleForm.addEventListener("submit", saveCustomerDisplayTitle);
elements.customerDisplayImageForm?.addEventListener("submit", saveCustomerDisplayImage);
elements.customerDisplayImage?.addEventListener("change", handleCustomerDisplayImageSelection);
elements.removeCustomerDisplayImage?.addEventListener("click", removeCustomerDisplayImage);
elements.zoomOut.addEventListener("click", () => stepAppScale(-1));
elements.zoomIn.addEventListener("click", () => stepAppScale(1));
elements.zoomReset.addEventListener("click", () => applyAppScale(100));
elements.openTypography.addEventListener("click", openTypographyPanel);
elements.typographyClose.addEventListener("click", closeTypographyPanel);
elements.typographyDone.addEventListener("click", closeTypographyPanel);
elements.typographySearch.addEventListener("input", () => renderTypographyControls(elements.typographySearch.value));
elements.typographyExpandAll.addEventListener("click", () => {
  elements.typographyControls.querySelectorAll("details").forEach((details) => { details.open = true; });
});
elements.typographyCollapseAll.addEventListener("click", () => {
  elements.typographyControls.querySelectorAll("details").forEach((details) => { details.open = false; });
});
elements.typographyResetAll.addEventListener("click", resetAllTypography);
document.querySelectorAll("[data-pdd-typography-preset]").forEach((button) => {
  button.addEventListener("click", () => applyTypographyPreset(button.dataset.pddTypographyPreset));
});
elements.typographyControls.addEventListener("click", (event) => {
  const step = event.target.closest("[data-pdd-typography-step]");
  if (step) {
    const control = typographyControl(step.dataset.pddTypographyVariable);
    const direction = Number(step.dataset.pddTypographyStep);
    if (control && (direction === -1 || direction === 1)) {
      updateTypography(control.variable, state.typography[control.variable] + direction * control.step, false);
      persistTypographyNow();
    }
    return;
  }

  const reset = event.target.closest("[data-pdd-typography-reset]");
  if (reset) {
    const control = typographyControl(reset.dataset.pddTypographyReset);
    if (control) {
      updateTypography(control.variable, control.defaultValue, false);
      persistTypographyNow();
    }
    return;
  }

  const resetGroup = event.target.closest("[data-pdd-typography-reset-group]");
  if (resetGroup) resetTypographyGroup(resetGroup.dataset.pddTypographyResetGroup);
});
elements.typographyControls.addEventListener("input", (event) => {
  const rangeVariable = event.target.dataset.pddTypographyRange;
  if (rangeVariable) {
    updateTypography(rangeVariable, event.target.value);
    return;
  }

  const numberVariable = event.target.dataset.pddTypographyNumber;
  const control = typographyControl(numberVariable);
  const numeric = Number(event.target.value);
  if (control && event.target.value.trim() !== "" && Number.isFinite(numeric) && numeric >= control.min && numeric <= control.max) {
    updateTypography(numberVariable, numeric);
  }
});
elements.typographyControls.addEventListener("change", (event) => {
  const variable = event.target.dataset.pddTypographyRange || event.target.dataset.pddTypographyNumber;
  const control = typographyControl(variable);
  if (!control) return;
  const raw = String(event.target.value).trim();
  if (!raw || !Number.isFinite(Number(raw))) {
    syncTypographyInputs(variable);
    return;
  }
  updateTypography(variable, raw, false);
  persistTypographyNow();
});
elements.typographyControls.addEventListener("focusin", (event) => {
  const row = event.target.closest("[data-pdd-typography-row]");
  const control = typographyControl(row?.dataset.pddTypographyRow);
  if (control) updateTypographyPreview(control, state.typography[control.variable]);
});
elements.connectBle.addEventListener("click", () => void changeScaleConnection("ble"));
elements.connectSerial.addEventListener("click", () => void changeScaleConnection("serial"));
elements.disconnectScale.addEventListener("click", () => void changeScaleConnection("disconnect"));

document.querySelectorAll(".pdd-dialog").forEach((dialog) => {
  dialog.addEventListener("click", (event) => {
    if (event.target === dialog) closeDialog(dialog);
  });
  dialog.addEventListener("close", () => {
    const returnFocus = state.dialogFocus.get(dialog);
    state.dialogFocus.delete(dialog);
    window.setTimeout(() => returnFocus?.focus?.(), 0);
  });
});

document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && !elements.typographyPanel.hidden) {
    event.preventDefault();
    closeTypographyPanel();
  }
});

window.addEventListener("auth:expired", () => setMessage("Tu sesión venció. Inicia sesión nuevamente; los ocho borradores permanecen en este navegador.", "error"));
window.addEventListener("storage", (event) => {
  if (event.key === viewStorageKey) applyAppScale(storedAppScale(), false);
  if (event.key === typographyStorageKey) {
    const restored = storedTypographyPreferences(event.newValue);
    applyTypographyValues(restored.values);
    syncTypographyInputs();
    updateTypographyOverview();
    setTypographySaveStatus("Actualizado desde otra pestaña", restored.valid ? "" : "session-only");
  }
});
window.addEventListener("pageshow", (event) => {
  if (!event.persisted) return;
  if (!ownsDispatchStation()) return;
  const restored = storedTypographyPreferences();
  applyTypographyValues(restored.values);
  syncTypographyInputs();
  updateTypographyOverview();
  initializeScales();
  if (!state.loading && state.catalog.branch) {
    configureProductScaleForCurrentBranch();
    renderScale(state.scale.getState());
    void restoreScale();
  }
  initializeProductCustomerDisplaySync();
});
window.addEventListener("pagehide", (event) => {
  if (state.typographySaveTimer) persistTypographyNow();
  if (!event.persisted) resetProductCustomerDisplay();
  if (productCustomerDisplayStorageTimer) {
    globalThis.clearTimeout(productCustomerDisplayStorageTimer);
    productCustomerDisplayStorageTimer = null;
  }
  if (productCustomerDisplayHeartbeatTimer) {
    globalThis.clearInterval(productCustomerDisplayHeartbeatTimer);
    productCustomerDisplayHeartbeatTimer = null;
  }
  productCustomerDisplayChannel?.close();
  productCustomerDisplayChannel = null;
  state.scales.forEach(scale => void scale.destroy());
});
document.addEventListener("visibilitychange", () => {
  if (!document.hidden && !state.loading && ownsDispatchStation()) void restoreScale();
});
window.addEventListener("focus", () => {
  if (stationNumber !== 2 || state.loading || !ownsDispatchStation()) return;
  void restoreScale();
});

function updateClock() {
  elements.clock.textContent = new Intl.DateTimeFormat("es-CO", {
    hour: "2-digit",
    minute: "2-digit",
    second: "2-digit",
    hour12: false
  }).format(new Date());
}

updateClock();
window.setInterval(updateClock, 1000);
applyAppScale(storedAppScale(), false);
initializeTypography();
renderAll();
void loadCatalog();

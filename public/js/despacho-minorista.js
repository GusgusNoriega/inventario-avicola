import { apiRequest } from "./api-client.js";
import {
  getRetailDispatchErrorPresentation,
  getRetailLocalActionErrorPresentation
} from "./retail-dispatch-errors.js";
import {
  buildRetailTicketPrintData,
  printWeightControlTicket
} from "./ticket-printer.js";
import {
  buildRetailDeliveryPayload,
  resolveRetailDeliveryMode,
  RETAIL_DELIVERY_MODE_COMPANY_TRUCK,
  RETAIL_DELIVERY_MODE_CUSTOMER_PICKUP,
  RETAIL_DELIVERY_MODE_PENDING_ASSIGNMENT
} from "./retail-delivery-mode.js";
import {
  calculateRetailWeightAdjustment,
  RETAIL_PROCESSED_CHICKEN_CODE
} from "./retail-weight-calculation.js";
import {
  buildRetailScaleStorageKey,
  RetailScaleController,
  migrateLegacyRetailScaleStorage,
  RETAIL_SCALE_SERIAL_DEFAULTS
} from "./despacho-minorista-balanza.js";
import {
  buildRetailCustomerDisplayChannelName,
  buildRetailCustomerDisplayPayload,
  buildRetailCustomerDisplayStorageKey,
  resolveRetailCustomerDisplayWeights,
  RETAIL_CUSTOMER_DISPLAY_REQUEST_TYPE,
  RETAIL_CUSTOMER_DISPLAY_RESET_TYPE
} from "./retail-customer-display.js";
import { filterAndRankRetailClients } from "./retail-client-search.js";
import { newestRecordsFirst } from "./record-order.js";

import { claimDispatchStation, matchesRetailTicket } from "./dispatch-integrity.js?v=retail-captures-1";

const retailStationElement = document.querySelector("#retailStation");
const RETAIL_STATION = String(retailStationElement?.dataset.retailStation || "1");
const ownsDispatchStation = await claimDispatchStation("minorista-" + RETAIL_STATION);
const RETAIL_API_BASE = String(retailStationElement?.dataset.retailApiBase || "/despacho-minorista");
const JOURNEY_PRICE_MANAGEMENT_ENABLED = retailStationElement?.dataset.journeyPriceManagementEnabled === "true";
const RETAIL_CUSTOMER_DISPLAY_PRODUCER_SESSION_KEY = `sistema-pollos-pantalla-cliente-minorista-${RETAIL_STATION}-productor-v1`;
const RETAIL_CUSTOMER_DISPLAY_INSTANCE_SESSION_KEY = `sistema-pollos-pantalla-cliente-minorista-${RETAIL_STATION}-instancia-v1`;
const RETAIL_CUSTOMER_DISPLAY_CHANNEL_NAME = buildRetailCustomerDisplayChannelName(RETAIL_STATION);
const STORAGE_PREFIX = RETAIL_STATION === "1"
  ? "sistema-pollos-retail-dispatch-v2-branch"
  : `sistema-pollos-retail-dispatch-v2-station-${RETAIL_STATION}-branch`;
const OPERATION_SALE = "DESPACHO";
const OPERATION_RETURN = "DEVOLUCION";
const PUBLIC_SALE_LABEL = "Venta público";
const SEX_MALE = "MACHO";
const RETAIL_DRESSED_CHICKEN_CODE = "POLLO_PELADO";
const RETAIL_TURKEY_CODE = "PAVO";
const RETAIL_TURKEY_TRAY_CODE = "JABA_PAVO_9KG";
const MAX_RETAIL_BIRD_QUANTITY = 40;
const STATION_2_LIST_ADJUSTMENT_CODES = [
  "MACHO_CERRADO",
  "MACHO_ABIERTO",
  "HEMBRA_CERRADA",
  "HEMBRA_ABIERTA"
];
const STATION_2_PROCESSED_LIST_INDEX = 0;
const STATION_2_TURKEY_LIST_INDEX = 5;
const STATION_2_PREVIOUS_LIST_LAYOUT_VERSION = "processed-first-v1";
const STATION_2_LIST_LAYOUT_VERSION = "processed-first-turkey-last-v1";
const LIST_COUNT = RETAIL_STATION === "1" ? 8 : 6;
const MONEY_DECIMALS = 2;
const MONEY_FACTOR = 10 ** MONEY_DECIMALS;
const TICKET_PRICE_OVERRIDE_VERSION = RETAIL_STATION === "2" ? 2 : 1;
const JOURNEY_PRICE_REFRESH_INTERVAL_MS = 15000;
const LIST_CLASSES = [
  "is-list-1",
  "is-list-2",
  "is-list-3",
  "is-list-4",
  "is-list-5",
  "is-list-6",
  "is-list-7",
  "is-list-8"
];
const RETAIL_PRODUCT_TYPE_CODES = new Set([
  RETAIL_DRESSED_CHICKEN_CODE,
  RETAIL_PROCESSED_CHICKEN_CODE,
  RETAIL_TURKEY_CODE
]);
const RETAIL_JOURNEY_PRICE_TYPE_CODES = new Set([
  RETAIL_DRESSED_CHICKEN_CODE,
  RETAIL_PROCESSED_CHICKEN_CODE,
  RETAIL_TURKEY_CODE
]);
const TYPOGRAPHY_STORAGE_KEY = RETAIL_STATION === "1"
  ? "sistema-pollos-retail-typography-v1"
  : `sistema-pollos-retail-typography-v1-station-${RETAIL_STATION}`;
const TYPOGRAPHY_GROUPS = [
  {
    label: "Vista principal",
    controls: [
      { label: "Texto general", variable: "--rd-font-base", defaultValue: 16, min: 8, max: 32, step: 1 },
      { label: "Encabezado", variable: "--rd-font-header", defaultValue: 12, min: 8, max: 28, step: 1 },
      { label: "Estado de balanza", variable: "--rd-font-scale-status", defaultValue: 10, min: 8, max: 24, step: 1 },
      { label: "Lectura principal", variable: "--rd-font-scale-reading", defaultValue: 68, min: 32, max: 120, step: 1 },
      { label: "Botón de captura", variable: "--rd-font-capture-button", defaultValue: 14, min: 9, max: 32, step: 1 },
      { label: "Etiquetas de panel", variable: "--rd-font-panel-label", defaultValue: 10, min: 8, max: 24, step: 1 },
      { label: "Valores de panel", variable: "--rd-font-panel-value", defaultValue: 16, min: 9, max: 36, step: 1 }
    ]
  },
  {
    label: "Selección del producto",
    controls: [
      { label: "Tipos de pollo", variable: "--rd-font-chicken-type", defaultValue: 14, min: 9, max: 32, step: 1 },
      { label: "Presentación y género", variable: "--rd-font-presentation", defaultValue: 14, min: 9, max: 32, step: 1 }
    ]
  },
  {
    label: "Listas de venta",
    controls: [
      { label: "Selector de lista", variable: "--rd-font-list-selector", defaultValue: 11, min: 8, max: 28, step: 1 },
      { label: "Encabezado de lista", variable: "--rd-font-list-header", defaultValue: 11, min: 8, max: 28, step: 1 },
      { label: "Cabecera de tabla", variable: "--rd-font-table-header", defaultValue: 9, min: 8, max: 24, step: 1 },
      { label: "Registros de tabla", variable: "--rd-font-table-cell", defaultValue: 11, min: 8, max: 28, step: 1 },
      { label: "Totales de lista", variable: "--rd-font-list-total", defaultValue: 10, min: 8, max: 28, step: 1 }
    ]
  },
  {
    label: "Acciones y estado",
    controls: [
      { label: "Acciones", variable: "--rd-font-actions", defaultValue: 10, min: 8, max: 28, step: 1 },
      { label: "Barra de estado", variable: "--rd-font-status-bar", defaultValue: 10, min: 8, max: 24, step: 1 }
    ]
  },
  {
    label: "Ventanas y configuración",
    controls: [
      { label: "Texto de ventanas", variable: "--rd-font-modal-text", defaultValue: 12, min: 8, max: 28, step: 1 },
      { label: "Títulos de ventanas", variable: "--rd-font-modal-title", defaultValue: 20, min: 12, max: 40, step: 1 },
      { label: "Campos de ventanas", variable: "--rd-font-modal-field", defaultValue: 12, min: 8, max: 30, step: 1 },
      { label: "Botones de ventanas", variable: "--rd-font-modal-button", defaultValue: 12, min: 8, max: 30, step: 1 }
    ]
  }
];
const TYPOGRAPHY_CONTROLS = TYPOGRAPHY_GROUPS.flatMap((group) => group.controls);

function getRetailCustomerDisplayProducerId() {
  try {
    const existingId = sessionStorage.getItem(RETAIL_CUSTOMER_DISPLAY_PRODUCER_SESSION_KEY);
    if (existingId) {
      return existingId;
    }

    const generatedId = globalThis.crypto?.randomUUID?.()
      || `minorista-${RETAIL_STATION}-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    sessionStorage.setItem(RETAIL_CUSTOMER_DISPLAY_PRODUCER_SESSION_KEY, generatedId);
    return generatedId;
  } catch {
    return globalThis.crypto?.randomUUID?.()
      || `minorista-${RETAIL_STATION}-${Date.now()}-${Math.random().toString(16).slice(2)}`;
  }
}

function getRetailCustomerDisplayProducerInstance() {
  const currentTimestamp = Date.now();

  try {
    const previousInstance = Number(
      sessionStorage.getItem(RETAIL_CUSTOMER_DISPLAY_INSTANCE_SESSION_KEY)
    );
    const nextInstance = Number.isSafeInteger(previousInstance) && previousInstance > 0
      ? Math.max(currentTimestamp, previousInstance + 1)
      : currentTimestamp;
    sessionStorage.setItem(RETAIL_CUSTOMER_DISPLAY_INSTANCE_SESSION_KEY, String(nextInstance));
    return nextInstance;
  } catch {
    return currentTimestamp;
  }
}

const RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID = getRetailCustomerDisplayProducerId();
const RETAIL_CUSTOMER_DISPLAY_PRODUCER_INSTANCE = getRetailCustomerDisplayProducerInstance();
const RETAIL_CUSTOMER_DISPLAY_STORAGE_KEY = buildRetailCustomerDisplayStorageKey(
  RETAIL_STATION,
  RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID
);

const elements = {
  station: document.querySelector("#retailStation"),
  form: document.querySelector("#retailWeighingForm"),
  branchName: document.querySelector("#retailBranchName"),
  clock: document.querySelector("#retailClock"),
  scaleTopStatus: document.querySelector("#retailScaleTopStatus"),
  openCustomerDisplay: document.querySelector("#retailOpenCustomerDisplay"),
  openSettings: document.querySelector("#retailOpenSettings"),
  trayType: document.querySelector("#retailTrayType"),
  trayCount: document.querySelector("#retailTrayCount"),
  trayCountTrigger: document.querySelector("#retailTrayCountTrigger"),
  trayCountValue: document.querySelector("#retailTrayCountValue"),
  trayCountLabel: document.querySelector("#retailTrayCountLabel"),
  birdsPerTray: document.querySelector("#retailBirdsPerTray"),
  birdsPerTrayTrigger: document.querySelector("#retailBirdsPerTrayTrigger"),
  birdsPerTrayValue: document.querySelector("#retailBirdsPerTrayValue"),
  birdsPerTrayLabel: document.querySelector("#retailBirdsPerTrayLabel"),
  birdsPerTrayAccessibleLabel: document.querySelector("#retailBirdsPerTrayAccessibleLabel"),
  birdsPerTrayModalTitle: document.querySelector("#retailBirdsPerTrayModalTitle"),
  birdsPerTrayOptions: document.querySelector(".rd-birds-per-tray-options"),
  rawWeightInput: document.querySelector("#retailRawWeightInput"),
  manualWeightTrigger: document.querySelector("#retailManualWeightTrigger"),
  openManualWeight: document.querySelector("#retailOpenManualWeight"),
  adjustedWeight: document.querySelector("#retailAdjustedWeight"),
  adjustmentReadingHint: document.querySelector(".rd-adjusted-reading > span"),
  weightSourceLabel: document.querySelector("#retailWeightSourceLabel"),
  captureState: document.querySelector("#retailCaptureState"),
  captureWeight: document.querySelector("#retailCaptureWeight"),
  priceCard: document.querySelector("#retailPriceCard"),
  pricePreview: document.querySelector("#retailPricePreview"),
  priceSource: document.querySelector("#retailPriceSource"),
  grossPreview: document.querySelector("#retailGrossPreview"),
  tarePreview: document.querySelector("#retailTarePreview"),
  tareDetail: document.querySelector("#retailTareDetail"),
  netPreview: document.querySelector("#retailNetPreview"),
  weighingTotalPreview: document.querySelector("#retailWeighingTotalPreview"),
  birdTotalPreview: document.querySelector("#retailBirdTotalPreview"),
  adjustments: document.querySelector("#retailAdjustments"),
  listSelectionHint: document.querySelector("#retailListSelectionHint"),
  listsGrid: document.querySelector("#retailListsGrid"),
  assignClient: document.querySelector("#retailAssignClient"),
  removeWeighing: document.querySelector("#retailRemoveWeighing"),
  assignPrice: document.querySelector("#retailAssignPrice"),
  saveDispatch: document.querySelector("#retailSaveDispatch"),
  message: document.querySelector("#retailMessage"),
  activeListNumber: document.querySelector("#retailActiveListNumber"),
  totalWeighings: document.querySelector("#retailTotalWeighings"),
  totalTrays: document.querySelector("#retailTotalTrays"),
  totalBirds: document.querySelector("#retailTotalBirds"),
  totalNet: document.querySelector("#retailTotalNet"),
  totalAmount: document.querySelector("#retailTotalAmount"),
  lastTicket: document.querySelector("#retailLastTicket"),
  trayCountModal: document.querySelector("#retailTrayCountModal"),
  birdsPerTrayModal: document.querySelector("#retailBirdsPerTrayModal"),
  manualWeightEntry: document.querySelector("#retailManualWeightEntry"),
  removeWeighingModal: document.querySelector("#retailRemoveWeighingModal"),
  removeWeighingPreview: document.querySelector("#retailRemoveWeighingPreview"),
  confirmRemoveWeighing: document.querySelector("#retailConfirmRemoveWeighing"),
  clientModal: document.querySelector("#retailClientModal"),
  clientSearch: document.querySelector("#retailClientSearch"),
  clientOptions: document.querySelector("#retailClientOptions"),
  directPriceInput: document.querySelector("#retailDirectPriceInput"),
  deliveryModal: document.querySelector("#retailDeliveryModal"),
  deliveryForm: document.querySelector("#retailDeliveryForm"),
  deliverySummary: document.querySelector("#retailDeliverySummary"),
  deliveryModeOptions: document.querySelector("#retailDeliveryModeOptions"),
  deliveryFields: document.querySelector("#retailDeliveryFields"),
  deliveryTruck: document.querySelector("#retailDeliveryTruck"),
  deliveryDriver: document.querySelector("#retailDeliveryDriver"),
  deliveryMessage: document.querySelector("#retailDeliveryMessage"),
  confirmDelivery: document.querySelector("#retailConfirmDelivery"),
  errorModal: document.querySelector("#retailErrorModal"),
  errorModalCaption: document.querySelector("#retailErrorModalCaption"),
  errorModalTitle: document.querySelector("#retailErrorModalTitle"),
  errorModalMessage: document.querySelector("#retailErrorModalMessage"),
  errorModalDetails: document.querySelector("#retailErrorModalDetails"),
  errorModalHelp: document.querySelector("#retailErrorModalHelp"),
  errorLogin: document.querySelector("#retailErrorLogin"),
  retryPrint: document.querySelector("#retailRetryPrint"),
  settingsModal: document.querySelector("#retailSettingsModal"),
  settingsForm: document.querySelector("#retailSettingsForm"),
  settingsScaleName: document.querySelector("#retailSettingsScaleName"),
  settingsStatus: document.querySelector("#retailSettingsStatus"),
  connectBle: document.querySelector("#retailConnectBle"),
  connectSerial: document.querySelector("#retailConnectSerial"),
  disconnectScale: document.querySelector("#retailDisconnectScale"),
  manualScaleInput: document.querySelector("#retailManualScaleInput"),
  applyManualScale: document.querySelector("#retailApplyManualScale"),
  scaleRaw: document.querySelector("#retailScaleRaw"),
  baudRate: document.querySelector("#retailBaudRate"),
  dataBits: document.querySelector("#retailDataBits"),
  stopBits: document.querySelector("#retailStopBits"),
  parity: document.querySelector("#retailParity"),
  flowControl: document.querySelector("#retailFlowControl"),
  defaultAdjustment: document.querySelector("#retailDefaultAdjustment"),
  settingsAdjustments: document.querySelector("#retailSettingsAdjustments"),
  settingsMessage: document.querySelector("#retailSettingsMessage"),
  saveSettings: document.querySelector("#retailSaveSettings"),
  openTypography: document.querySelector("#retailOpenTypography"),
  typographyDrawer: document.querySelector("#retailTypographyDrawer"),
  typographyControls: document.querySelector("#retailTypographyControls"),
  typographyReset: document.querySelector("#retailTypographyReset"),
  typographyClose: document.querySelector("#retailTypographyClose"),
  touchKeyboard: document.querySelector("#retailTouchKeyboard"),
  touchKeyboardTitle: document.querySelector("#retailTouchKeyboardTitle"),
  touchKeyboardValue: document.querySelector("#retailTouchKeyboardValue"),
  touchKeyboardKeys: document.querySelector("#retailTouchKeyboardKeys")
};

const state = {
  catalog: {
    branch: null,
    clients: [],
    general_prices: {},
    chicken_types: [],
    tray_types: [],
    delivery_trucks: [],
    delivery_drivers: [],
    adjustments: [],
    scale: null
  },
  activeList: 0,
  chickenType: null,
  lastNonTurkeyTrayCode: null,
  sex: SEX_MALE,
  adjustmentCode: null,
  liveWeight: null,
  liveSource: null,
  liveReadingAt: null,
  liveReadingId: null,
  liveReadingStatus: "unknown",
  liveIsStable: false,
  liveIsFresh: false,
  liveRaw: "",
  pendingCapture: null,
  selectedItem: null,
  storageKey: null,
  lists: Array.from({ length: LIST_COUNT }, emptyList),
  scale: null,
  scaleState: null,
  loading: true,
  savingJourneyPrice: false,
  typography: {},
  deliveryMode: null,
  pendingPrintTicket: null
};
let retailCustomerDisplayChannel = null;
let retailCustomerDisplayRevision = 0;
let lastRetailCustomerDisplayStorageWrite = 0;
let pendingRetailCustomerDisplayStoragePayload = null;
let retailCustomerDisplayStorageTimer = null;
let retailCustomerDisplayHeartbeatTimer = null;
let journeyPriceRefreshPromise = null;
let journeyPriceRevision = 0;
const modalFocusOrigins = new Map();
const touchKeyboardState = {
  target: null,
  initialValue: "",
  buffer: "",
  mode: "text",
  decimalPlaces: null,
  layout: "default",
  uppercase: true,
  replaceOnNextKey: false,
  suppressOpen: false,
  acceptHandler: null,
  accepting: false,
  lockStation: false,
  focusOrigin: null
};

function createDraftId() {
  if (typeof globalThis.crypto?.randomUUID === "function") {
    return globalThis.crypto.randomUUID();
  }

  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (character) => {
    const random = Math.floor(Math.random() * 16);
    const value = character === "x" ? random : ((random & 0x3) | 0x8);
    return value.toString(16);
  });
}

function emptyList() {
  return {
    draftId: createDraftId(),
    clientId: "",
    operationType: OPERATION_SALE,
    ticketPriceOverrideVersion: TICKET_PRICE_OVERRIDE_VERSION,
    priceOverrides: {},
    items: [],
    saving: false
  };
}

function normalizeList(list) {
  const source = list && typeof list === "object" ? list : {};
  const clientId = String(source.clientId || "");
  const normalizedPriceOverrides = source.priceOverrides && typeof source.priceOverrides === "object"
    ? Object.fromEntries(
      Object.entries(source.priceOverrides)
        .map(([code, value]) => [code, roundMoney(value)])
        .filter(([, value]) => value > 0)
    )
    : {};
  const supportsTicketOverrides = Number(source.ticketPriceOverrideVersion)
    === TICKET_PRICE_OVERRIDE_VERSION;

  return {
    draftId: source.draftId || createDraftId(),
    clientId,
    operationType: source.operationType === OPERATION_RETURN ? OPERATION_RETURN : OPERATION_SALE,
    ticketPriceOverrideVersion: TICKET_PRICE_OVERRIDE_VERSION,
    priceOverrides: supportsTicketOverrides ? normalizedPriceOverrides : {},
    items: Array.isArray(source.items)
      ? source.items
        .filter((item) => item && item.adjustmentCode && Number(item.readWeight) > 0)
        .map((item) => ({ ...item, id: item.id || createDraftId() }))
      : [],
    saving: false
  };
}

function restoreLists(branchId) {
  state.storageKey = `${STORAGE_PREFIX}-${branchId}`;

  try {
    const storedPayload = JSON.parse(localStorage.getItem(state.storageKey));
    const storedLists = Array.isArray(storedPayload)
      ? storedPayload
      : storedPayload?.lists;
    if (Array.isArray(storedLists)) {
      let restoredLists = storedLists
        .slice(0, LIST_COUNT)
        .map(normalizeList);

      if (
        RETAIL_STATION === "2"
        && storedPayload?.layoutVersion !== STATION_2_LIST_LAYOUT_VERSION
        && storedPayload?.layoutVersion !== STATION_2_PREVIOUS_LIST_LAYOUT_VERSION
      ) {
        const legacyListCount = LIST_COUNT - 1;
        const processedList = restoredLists.length >= legacyListCount
          ? restoredLists[legacyListCount - 1]
          : emptyList();
        restoredLists = [
          processedList,
          ...restoredLists.slice(0, STATION_2_LIST_ADJUSTMENT_CODES.length)
        ];
      }

      while (restoredLists.length < LIST_COUNT) {
        restoredLists.push(emptyList());
      }

      state.lists = restoredLists;
      return;
    }
  } catch {
    // Si el almacenamiento está dañado, se inicia una estación limpia.
  }

  state.lists = Array.from({ length: LIST_COUNT }, emptyList);
}

function persistLists() {
  if (!state.storageKey || !ownsDispatchStation()) return;

  const serializable = state.lists.map((list) => ({
    draftId: list.draftId,
    clientId: list.clientId,
    operationType: list.operationType,
    ticketPriceOverrideVersion: TICKET_PRICE_OVERRIDE_VERSION,
    priceOverrides: list.priceOverrides,
    items: list.items
  }));

  try {
    const payload = RETAIL_STATION === "2"
      ? {
          layoutVersion: STATION_2_LIST_LAYOUT_VERSION,
          lists: serializable
        }
      : serializable;
    localStorage.setItem(state.storageKey, JSON.stringify(payload));
  } catch {
    // La venta continúa aunque el navegador no permita almacenamiento local.
  }
}

function recalculateDraftItems() {
  const availableChickenTypeCodes = new Set(
    state.catalog.chicken_types.map((type) => type.code)
  );

  state.lists.forEach((list, listIndex) => {
    list.priceOverrides = Object.fromEntries(
      Object.entries(list.priceOverrides || {})
        .filter(([code]) => availableChickenTypeCodes.has(code))
        .map(([code, value]) => [code, roundMoney(value)])
        .filter(([, value]) => value > 0)
    );
    list.items = list.items
      .filter((item) => availableChickenTypeCodes.has(item.chickenTypeCode))
      .map((item) => {
        const fixedAdjustment = station2AdjustmentForList(listIndex);
        const adjustmentCode = fixedAdjustment?.code || item.adjustmentCode;
        const adjustment = state.catalog.adjustments.find((entry) => entry.code === adjustmentCode);
        const tray = state.catalog.tray_types.find((entry) => entry.code === item.trayTypeCode);
        if (!adjustment || !tray) return item;

        const trayCount = Number(item.trayCount || 0);
        const birdsPerTray = Number(item.birdsPerTray || 0);
        const {
          birds,
          adjustmentGrams,
          totalAdjustmentGrams
        } = calculateRetailWeightAdjustment({
          chickenTypeCode: item.chickenTypeCode,
          trayCount,
          birdsPerTray,
          configuredAdjustmentGrams: adjustment.additional_grams
        });
        const grossWeight = roundWeight(Number(item.readWeight || 0) + totalAdjustmentGrams / 1000);
        const tareWeight = roundWeight(trayCount * Number(tray.weight_kg || 0));

        return {
          ...item,
          adjustmentCode: adjustment.code,
          adjustmentName: isProcessedChickenType(item.chickenTypeCode)
            ? "Sin merma"
            : isTurkeyType(item.chickenTypeCode)
              ? "Pavo · merma propia"
            : adjustment.name,
          chickenSex: adjustment.sex,
          presentation: adjustment.presentation,
          adjustmentGrams,
          totalAdjustmentGrams,
          trayTypeName: tray.name,
          birds,
          grossWeight,
          tareWeight,
          netWeight: roundWeight(grossWeight - tareWeight)
        };
      });
  });
  persistLists();
}

function escapeHtml(value) {
  return String(value ?? "")
    .replaceAll("&", "&amp;")
    .replaceAll("<", "&lt;")
    .replaceAll(">", "&gt;")
    .replaceAll('"', "&quot;")
    .replaceAll("'", "&#039;");
}

function roundWeight(value) {
  return Math.round((Number(value || 0) + Number.EPSILON) * 1000) / 1000;
}

function roundMoney(value) {
  const amount = Number(value);
  if (!Number.isFinite(amount)) return 0;
  const sign = Math.sign(amount) || 1;
  return sign * Math.round((Math.abs(amount) + Number.EPSILON) * MONEY_FACTOR) / MONEY_FACTOR;
}

function formatMoneyValue(value) {
  return roundMoney(value).toFixed(MONEY_DECIMALS);
}

function moneyToCents(value) {
  return Math.round(roundMoney(value) * MONEY_FACTOR);
}

function centsToMoney(value) {
  return Number(value || 0) / MONEY_FACTOR;
}

function hasAtMostMoneyDecimals(value) {
  return /^\d+(?:\.\d{1,2})?$/.test(String(value ?? "").trim());
}

function formatWeight(value) {
  return `${Number(value || 0).toFixed(3)} kg`;
}

function formatMoney(value, signed = false) {
  const amount = roundMoney(value);
  const prefix = signed && amount > 0 ? "+" : "";
  return `${prefix}S/ ${formatMoneyValue(amount)}`;
}

function setMessage(message, isError = false) {
  elements.message.textContent = message || "";
  elements.message.classList.toggle("is-error", Boolean(isError));
}

function showRetailError(presentation = {}) {
  if (touchKeyboardState.target && !elements.touchKeyboard?.hidden) {
    closeTouchKeyboard(true);
  }
  const details = Array.isArray(presentation.details)
    ? presentation.details.filter((detail) => detail?.value)
    : [];

  elements.errorModalCaption.textContent = presentation.caption || "Error al grabar";
  elements.errorModalTitle.textContent = presentation.title || "No se registró el ticket";
  elements.errorModalMessage.textContent = presentation.message || "No se pudo grabar el despacho.";
  elements.errorModalHelp.textContent = presentation.help
    || "La lista y sus pesadas se conservan para que puedas corregir el problema y volver a intentar.";
  elements.errorLogin.hidden = presentation.action !== "login";
  elements.retryPrint.hidden = !presentation.canRetryPrint;
  elements.errorModalDetails.replaceChildren();
  elements.errorModalDetails.hidden = details.length === 0;

  details.forEach((detail) => {
    const wrapper = document.createElement("div");
    const label = document.createElement("dt");
    const value = document.createElement("dd");
    wrapper.className = "rd-error-detail";
    label.textContent = detail.label || "Motivo";
    value.textContent = detail.value;
    wrapper.append(label, value);
    elements.errorModalDetails.appendChild(wrapper);
  });

  openModal(elements.errorModal);
}

function showLocalActionIssue(options = {}) {
  const presentation = getRetailLocalActionErrorPresentation(options);
  setMessage(presentation.summary, true);
  showRetailError(presentation);
}

function showCaptureIssue(options = {}) {
  const details = [
    {
      label: "Estación",
      value: RETAIL_STATION === "2" ? "Despacho minorista 2" : "Despacho minorista 1"
    },
    { label: "Lista activa", value: `Lista ${state.activeList + 1}` },
    ...(Array.isArray(options.details) ? options.details : [])
  ];

  showLocalActionIssue({
    caption: "Captura bloqueada",
    ...options,
    details
  });
}

function unavailableReadingPresentation(availability) {
  const scaleState = availability.scaleState || {};
  const weight = Number.isFinite(availability.weight) && availability.weight > 0
    ? formatWeight(availability.weight)
    : "Sin peso válido";
  const source = availability.source === "manual"
    ? "Ingreso manual"
    : availability.source === "ble"
      ? "Balanza Bluetooth"
      : availability.source === "serial"
        ? "Balanza serial"
        : "Sin origen de lectura";

  if (availability.isPhysical && !availability.connectionMatches) {
    return {
      title: "La balanza no está conectada",
      message: "No se agregó la pesada porque la lectura no pertenece a una conexión activa.",
      details: [
        { label: "Lectura detectada", value: weight },
        { label: "Origen", value: source },
        { label: "Motivo", value: "La conexión física de la balanza está cerrada o cambió." }
      ],
      help: "Abre la configuración, conecta la balanza de esta estación y espera una lectura estable antes de capturar."
    };
  }

  if (!Number.isFinite(availability.weight) || availability.weight <= 0) {
    return {
      title: "No hay un peso válido para capturar",
      message: "No se agregó la pesada porque la balanza no muestra un valor mayor que cero.",
      details: [
        { label: "Peso detectado", value: weight },
        { label: "Origen", value: source }
      ],
      help: "Coloca el producto en la balanza o ingresa un peso manual mayor que cero y vuelve a intentar."
    };
  }

  if (availability.isExpired || state.liveReadingStatus === "stale" || scaleState.isFresh === false) {
    return {
      title: "La lectura ya venció",
      message: "No se agregó la pesada porque el peso dejó de ser reciente.",
      details: [
        { label: "Último peso", value: weight },
        { label: "Origen", value: source },
        { label: "Motivo", value: "La balanza no ha confirmado una muestra reciente." }
      ],
      help: "Mueve o vuelve a colocar el producto y espera una nueva lectura estable antes de capturar."
    };
  }

  if (state.liveReadingStatus === "unstable" || scaleState.isStable === false) {
    return {
      title: "El peso todavía está inestable",
      message: "No se agregó la pesada porque la balanza aún está variando.",
      details: [
        { label: "Peso detectado", value: weight },
        { label: "Origen", value: source },
        { label: "Motivo", value: "Faltan muestras coincidentes para confirmar el peso." }
      ],
      help: "Deja el producto quieto sobre la balanza y vuelve a presionar Capturar cuando indique Peso estable."
    };
  }

  return {
    title: "La lectura aún no está lista",
    message: "No se agregó la pesada porque faltan datos de confirmación de la lectura.",
    details: [
      { label: "Peso detectado", value: weight },
      { label: "Origen", value: source },
      { label: "Estado", value: scaleState.statusMessage || "Esperando confirmación de la balanza" }
    ],
    help: "Espera a que la pantalla indique Peso estable y vuelve a presionar Capturar."
  };
}

function showRegistrationIssue(message, details = [], title = "Revisa los datos del ticket") {
  showLocalActionIssue({
    caption: "Datos por corregir",
    title,
    message,
    details: details.length ? details : [{ label: "Registro", value: message }]
  });
}

function setSettingsMessage(message, isError = false) {
  elements.settingsMessage.textContent = message || "";
  elements.settingsMessage.classList.toggle("is-error", Boolean(isError));
}

function activeList() {
  return state.lists[state.activeList];
}

function activePendingCapture() {
  const pending = state.pendingCapture;
  return pending
    && pending.listIndex === state.activeList
    && pending.reading
    ? pending
    : null;
}

function selectedTray() {
  return state.catalog.tray_types.find((tray) => tray.code === elements.trayType.value) || null;
}

function chickenTypeByCode(code) {
  const normalizedCode = String(code || "").toUpperCase();
  return state.catalog.chicken_types.find(
    (type) => String(type.code || "").toUpperCase() === normalizedCode
  ) || null;
}

function isProcessedChickenType(code = state.chickenType) {
  return String(code || "").toUpperCase() === RETAIL_PROCESSED_CHICKEN_CODE;
}

function isTurkeyType(code = state.chickenType) {
  return String(code || "").toUpperCase() === RETAIL_TURKEY_CODE;
}

function selectChickenType(code) {
  const chickenType = chickenTypeByCode(code);
  if (!chickenType) return false;
  const previousCode = state.chickenType;
  state.chickenType = chickenType.code;
  if (previousCode !== chickenType.code) {
    syncTraySelectionForProductChange(previousCode, chickenType.code);
  }
  return true;
}

function setBirdCapacityFromSelectedTray() {
  const tray = selectedTray();
  if (!tray?.bird_capacity) return;

  elements.birdsPerTray.value = Math.min(
    MAX_RETAIL_BIRD_QUANTITY,
    Math.max(1, Math.round(Number(tray.bird_capacity)))
  );
}

function syncTraySelectionForProductChange(previousCode, nextCode) {
  if (!elements.trayType.options.length) return;

  if (String(nextCode || "").toUpperCase() === RETAIL_TURKEY_CODE) {
    const currentCode = elements.trayType.value;
    if (currentCode && currentCode !== RETAIL_TURKEY_TRAY_CODE) {
      state.lastNonTurkeyTrayCode = currentCode;
    }

    const turkeyTray = state.catalog.tray_types.find((tray) => tray.code === RETAIL_TURKEY_TRAY_CODE);
    if (turkeyTray) {
      elements.trayType.value = turkeyTray.code;
      setBirdCapacityFromSelectedTray();
    }
    return;
  }

  if (
    String(previousCode || "").toUpperCase() === RETAIL_TURKEY_CODE
    && elements.trayType.value === RETAIL_TURKEY_TRAY_CODE
  ) {
    const restoreTray = state.catalog.tray_types.find(
      (tray) => tray.code === state.lastNonTurkeyTrayCode && tray.code !== RETAIL_TURKEY_TRAY_CODE
    ) || state.catalog.tray_types.find((tray) => tray.code !== RETAIL_TURKEY_TRAY_CODE);

    if (restoreTray) {
      elements.trayType.value = restoreTray.code;
      setBirdCapacityFromSelectedTray();
    }
  }
}

function ensureDressedChickenTypeSelection() {
  if (selectChickenType(RETAIL_DRESSED_CHICKEN_CODE)) return;
  state.chickenType = state.catalog.chicken_types[0]?.code || null;
}

function selectedChickenType() {
  return chickenTypeByCode(state.chickenType);
}

function selectedAdjustment() {
  return state.catalog.adjustments.find((adjustment) => adjustment.code === state.adjustmentCode) || null;
}

function isStation2ProcessedList(listIndex = state.activeList) {
  return RETAIL_STATION === "2"
    && Number(listIndex) === STATION_2_PROCESSED_LIST_INDEX;
}

function isStation2TurkeyList(listIndex = state.activeList) {
  return RETAIL_STATION === "2"
    && Number(listIndex) === STATION_2_TURKEY_LIST_INDEX;
}

function station2AdjustmentForList(listIndex) {
  if (RETAIL_STATION !== "2") return null;
  if (isStation2TurkeyList(listIndex)) {
    return state.catalog.adjustments.find((adjustment) => adjustment.code === RETAIL_TURKEY_CODE) || null;
  }
  const code = STATION_2_LIST_ADJUSTMENT_CODES[Number(listIndex) - 1];
  return state.catalog.adjustments.find((adjustment) => adjustment.code === code) || null;
}

function syncStation2ChickenTypeWithActiveList() {
  if (RETAIL_STATION !== "2") return;
  if (isStation2ProcessedList()) {
    if (!selectChickenType(RETAIL_PROCESSED_CHICKEN_CODE)) {
      state.chickenType = null;
    }
    return;
  }
  if (isStation2TurkeyList()) {
    if (!selectChickenType(RETAIL_TURKEY_CODE)) {
      state.chickenType = null;
    }
    return;
  }
  ensureDressedChickenTypeSelection();
}

function syncStation2AdjustmentWithActiveList() {
  if (RETAIL_STATION !== "2") return;
  if (isStation2ProcessedList()) {
    const baseAdjustment = state.catalog.adjustments.find((adjustment) => adjustment.is_default)
      || state.catalog.adjustments[0];
    state.adjustmentCode = baseAdjustment?.code || "";
    state.sex = baseAdjustment?.sex || SEX_MALE;
    return;
  }
  if (isStation2TurkeyList()) {
    const turkeyAdjustment = state.catalog.adjustments.find(
      (adjustment) => adjustment.code === RETAIL_TURKEY_CODE
    );
    state.adjustmentCode = turkeyAdjustment?.code || "";
    state.sex = turkeyAdjustment?.sex || RETAIL_TURKEY_CODE;
    return;
  }
  const adjustment = station2AdjustmentForList(state.activeList);
  if (!adjustment) {
    state.adjustmentCode = "";
    state.sex = SEX_MALE;
    return;
  }
  state.adjustmentCode = adjustment.code;
  state.sex = adjustment.sex || SEX_MALE;
}

function clientFor(list = activeList()) {
  return state.catalog.clients.find((client) => String(client.id) === String(list.clientId)) || null;
}

function isPublicSale(list = activeList()) {
  return RETAIL_STATION === "2"
    && list.operationType === OPERATION_SALE
    && !list.clientId;
}

function customerLabelFor(list = activeList()) {
  return clientFor(list)?.name || (isPublicSale(list) ? PUBLIC_SALE_LABEL : "Cliente pendiente");
}

function normalizePriceRecord(record) {
  if (record === null || record === undefined || record === "") return null;
  if (typeof record === "object") {
    const rawValue = Number(record.price_kg ?? record.priceKg ?? record.value);
    const value = roundMoney(rawValue);
    return Number.isFinite(rawValue) && value > 0
      ? { value, source: String(record.source || record.origin || "VIGENTE") }
      : null;
  }

  const rawValue = Number(record);
  const value = roundMoney(rawValue);
  return Number.isFinite(rawValue) && value > 0 ? { value, source: "VIGENTE" } : null;
}

function currentClientPrice(list, chickenTypeCode) {
  const client = clientFor(list);
  if (!client) return null;

  const prices = client.prices || client.prices_kg || client.pricesKg || {};
  const direct = prices[chickenTypeCode];
  if (direct !== undefined) return normalizePriceRecord(direct);

  const legacyKeys = {
    POLLO_VIVO: "pollo_vivo",
    POLLO_PELADO: "pollo_pelado",
    POLLO_BENEFICIADO: "pollo_beneficiado",
    PAVO: "pavo"
  };

  return normalizePriceRecord(prices[legacyKeys[chickenTypeCode]]);
}

function currentGeneralPrice(chickenTypeCode) {
  const prices = state.catalog.general_prices || {};
  return normalizePriceRecord(prices[chickenTypeCode]);
}

function basePrice(list, chickenTypeCode) {
  const client = clientFor(list);
  const clientPrice = client ? currentClientPrice(list, chickenTypeCode) : null;

  return clientPrice || currentGeneralPrice(chickenTypeCode);
}

function effectivePrice(list, chickenTypeCode) {
  const override = list.priceOverrides?.[chickenTypeCode];
  if (override !== undefined && override !== null && override !== "") {
    const rawValue = Number(override);
    const value = roundMoney(rawValue);
    if (Number.isFinite(rawValue) && value > 0) return { value, source: "MANUAL" };
  }

  return basePrice(list, chickenTypeCode);
}

function missingPriceTypes(list) {
  return [...new Set(list.items.map((item) => item.chickenTypeCode))]
    .filter((code) => !effectivePrice(list, code));
}

function lineAmount(list, item) {
  const price = effectivePrice(list, item.chickenTypeCode)?.value;
  if (!Number.isFinite(price)) return null;
  return roundMoney(Number(item.netWeight || 0) * price);
}

function listTotals(list) {
  const sign = list.operationType === OPERATION_RETURN ? -1 : 1;

  return list.items.reduce((totals, item) => {
    const amount = lineAmount(list, item);
    totals.trays += Number(item.trayCount || 0);
    totals.birds += Number(item.birds || 0);
    totals.gross += Number(item.grossWeight || 0);
    totals.tare += Number(item.tareWeight || 0);
    totals.net += Number(item.netWeight || 0);
    if (amount !== null) totals.amountCents += sign * moneyToCents(amount);
    totals.amount = centsToMoney(totals.amountCents);
    return totals;
  }, {
    weighings: list.items.length,
    trays: 0,
    birds: 0,
    gross: 0,
    tare: 0,
    net: 0,
    amount: 0,
    amountCents: 0
  });
}

function buildCurrentRetailCustomerDisplayState() {
  const list = activeList();
  const totals = listTotals(list);
  const availability = liveReadingAvailability();
  const pendingCapture = activePendingCapture();
  const values = previewValues(pendingCapture?.reading?.readWeight);
  const fixedPresentation = station2AdjustmentForList(state.activeList);
  const selectedPresentation = isProcessedChickenType()
    ? "Pollo beneficiado · sin merma"
    : isTurkeyType()
      ? "Pavo · merma propia"
    : (fixedPresentation?.name || selectedAdjustment()?.name || "");
  const pricingComplete = missingPriceTypes(list).length === 0;
  const calculationAvailable = availability.fixedAdjustmentAvailable
    && Boolean(values.tray)
    && Boolean(values.adjustment)
    && Boolean(selectedChickenType());
  const displayWeights = resolveRetailCustomerDisplayWeights({
    hasReading: values.hasReading,
    readWeightKg: values.readWeight,
    netWeightKg: values.netWeight,
    calculationAvailable,
    isPhysical: pendingCapture
      ? pendingCapture.reading.source === "ble" || pendingCapture.reading.source === "serial"
      : availability.isPhysical,
    isFresh: pendingCapture ? true : availability.scaleState.isFresh,
    connectionMatches: pendingCapture ? true : availability.connectionMatches,
    isExpired: pendingCapture ? false : availability.isExpired
  });

  return buildRetailCustomerDisplayPayload({
    station: RETAIL_STATION,
    producerId: RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID,
    producerInstance: RETAIL_CUSTOMER_DISPLAY_PRODUCER_INSTANCE,
    revision: ++retailCustomerDisplayRevision,
    updatedAt: new Date().toISOString(),
    customerName: customerLabelFor(list),
    ticketLabel: `Lista ${state.activeList + 1}`,
    listNumber: state.activeList + 1,
    operationType: list.operationType,
    presentation: selectedPresentation,
    totals,
    pricingComplete,
    readWeightKg: displayWeights.readWeightKg,
    displayWeightKg: displayWeights.displayWeightKg,
    weightSource: pendingCapture?.reading?.source || state.liveSource,
    weightStatus: pendingCapture ? "captured" : (availability.isExpired ? "stale" : state.liveReadingStatus),
    isStable: pendingCapture ? true : availability.scaleState.isStable,
    isFresh: pendingCapture ? true : availability.scaleState.isFresh
  });
}

function flushRetailCustomerDisplayStorage() {
  if (!pendingRetailCustomerDisplayStoragePayload) {
    return;
  }

  try {
    localStorage.setItem(
      RETAIL_CUSTOMER_DISPLAY_STORAGE_KEY,
      JSON.stringify(pendingRetailCustomerDisplayStoragePayload)
    );
    lastRetailCustomerDisplayStorageWrite = Date.now();
    pendingRetailCustomerDisplayStoragePayload = null;
  } catch {
    // BroadcastChannel mantiene la pantalla en vivo si localStorage no está disponible.
  }
}

function persistRetailCustomerDisplayState(payload, forceStorage = false) {
  pendingRetailCustomerDisplayStoragePayload = payload;
  const remainingDelay = Math.max(
    100 - (Date.now() - lastRetailCustomerDisplayStorageWrite),
    0
  );

  if (forceStorage || remainingDelay === 0) {
    if (retailCustomerDisplayStorageTimer) {
      globalThis.clearTimeout(retailCustomerDisplayStorageTimer);
      retailCustomerDisplayStorageTimer = null;
    }
    flushRetailCustomerDisplayStorage();
    return;
  }

  if (!retailCustomerDisplayStorageTimer) {
    retailCustomerDisplayStorageTimer = globalThis.setTimeout(() => {
      retailCustomerDisplayStorageTimer = null;
      flushRetailCustomerDisplayStorage();
    }, remainingDelay);
  }
}

function publishRetailCustomerDisplayState(forceStorage = false) {
  const payload = buildCurrentRetailCustomerDisplayState();
  retailCustomerDisplayChannel?.postMessage(payload);
  persistRetailCustomerDisplayState(payload, forceStorage);
}

function initializeRetailCustomerDisplaySync() {
  if (!("BroadcastChannel" in globalThis)) {
    return;
  }

  retailCustomerDisplayChannel = new BroadcastChannel(RETAIL_CUSTOMER_DISPLAY_CHANNEL_NAME);
  retailCustomerDisplayChannel.addEventListener("message", (event) => {
    if (
      event.data?.type === RETAIL_CUSTOMER_DISPLAY_REQUEST_TYPE
      && String(event.data.station || "") === RETAIL_STATION
      && event.data.producerId === RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID
    ) {
      publishRetailCustomerDisplayState(true);
    }
  });
}

function resetRetailCustomerDisplay() {
  retailCustomerDisplayChannel?.postMessage({
    type: RETAIL_CUSTOMER_DISPLAY_RESET_TYPE,
    station: RETAIL_STATION,
    producerId: RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID
  });

  try {
    localStorage.removeItem(RETAIL_CUSTOMER_DISPLAY_STORAGE_KEY);
  } catch {
    // La ventana receptora también limpia la información al vencer su tiempo de vida.
  }
}

function openRetailCustomerDisplay(event) {
  event.preventDefault();
  const displayHref = elements.openCustomerDisplay?.href;
  if (!displayHref) {
    return;
  }

  publishRetailCustomerDisplayState(true);
  const displayUrl = new URL(displayHref, globalThis.location.href);
  displayUrl.searchParams.set("source", RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID);
  const windowName = `pantalla-cliente-minorista-${RETAIL_STATION}-${RETAIL_CUSTOMER_DISPLAY_PRODUCER_ID}`;
  const displayWindow = globalThis.open(
    displayUrl.toString(),
    windowName,
    "popup=yes,width=1280,height=800,resizable=yes,scrollbars=no"
  );

  if (displayWindow) {
    displayWindow.focus();
    return;
  }

  showLocalActionIssue({
    caption: "Ventana bloqueada",
    title: "No se pudo abrir la pantalla del cliente",
    message: "El navegador bloqueó la nueva ventana y no se cambió ningún dato del ticket.",
    details: [
      { label: "Estación", value: `Despacho minorista ${RETAIL_STATION}` },
      { label: "Acción necesaria", value: "Permite las ventanas emergentes para este sistema." }
    ],
    help: "Después de habilitar las ventanas emergentes, vuelve a presionar Pantalla cliente."
  });
}

function trayQuantityLabel(value) {
  const quantity = Number(value || 0);
  if (quantity === 0) return "Sin bandejas";
  return `${quantity} bandeja${quantity === 1 ? "" : "s"}`;
}

function previewValues(readWeightOverride = null) {
  const tray = selectedTray();
  const adjustment = selectedAdjustment();
  const sourceWeight = readWeightOverride ?? state.liveWeight;
  const parsedWeight = sourceWeight === null || sourceWeight === undefined || sourceWeight === ""
    ? null
    : Number(sourceWeight);
  const hasReading = Number.isFinite(parsedWeight) && parsedWeight >= 0;
  const readWeight = hasReading ? parsedWeight : null;
  const trayCount = Number(elements.trayCount.value || 0);
  const birdsPerTray = Number(elements.birdsPerTray.value || 0);
  const {
    birds,
    adjustmentGrams,
    totalAdjustmentGrams,
    appliesAdjustment
  } = calculateRetailWeightAdjustment({
    chickenTypeCode: state.chickenType,
    trayCount,
    birdsPerTray,
    configuredAdjustmentGrams: adjustment?.additional_grams
  });
  const grossWeight = readWeight > 0
    ? roundWeight(readWeight + totalAdjustmentGrams / 1000)
    : 0;
  const tareWeight = roundWeight(trayCount * Number(tray?.weight_kg || 0));
  const netWeight = roundWeight(grossWeight - tareWeight);

  return {
    tray,
    adjustment,
    hasReading,
    readWeight,
    trayCount,
    birdsPerTray,
    adjustmentGrams,
    totalAdjustmentGrams,
    grossWeight,
    tareWeight,
    netWeight,
    birds,
    appliesAdjustment
  };
}

function liveReadingAvailability() {
  const scaleState = state.scale?.getState?.() || state.scaleState || {};
  syncLiveScaleState(scaleState);
  const weight = Number.isFinite(scaleState.currentWeightKg)
    ? Number(scaleState.currentWeightKg)
    : null;
  const source = scaleState.readingSource || null;
  const readingAt = scaleState.readingAt || null;
  const readingId = scaleState.readingId || null;
  const isPhysical = source === "ble" || source === "serial";
  const connectionMatches = !isPhysical
    || (scaleState.status === "connected" && scaleState.connectionMode === source);
  const readingAtMs = Date.parse(readingAt || "");
  const freshnessMs = Number(scaleState.freshnessMs);
  const isExpired = isPhysical
    && Number.isFinite(readingAtMs)
    && Number.isFinite(freshnessMs)
    && Date.now() - readingAtMs > freshnessMs;
  const fixedAdjustmentAvailable = RETAIL_STATION !== "2"
    || isStation2ProcessedList()
    || isStation2TurkeyList()
    || Boolean(station2AdjustmentForList(state.activeList));
  const ready = Number.isFinite(weight)
    && weight > 0
    && Boolean(scaleState.isStable)
    && Boolean(scaleState.isFresh)
    && connectionMatches
    && Boolean(readingAt)
    && Boolean(readingId)
    && fixedAdjustmentAvailable
    && !state.loading;

  return {
    ready,
    weight,
    source,
    readingAt,
    readingId,
    isPhysical,
    isExpired,
    connectionMatches,
    fixedAdjustmentAvailable,
    scaleState
  };
}

function renderWeightPreview() {
  const availability = liveReadingAvailability();
  const pendingCapture = activePendingCapture();
  const values = previewValues(pendingCapture?.reading?.readWeight);
  const calculationsAvailable = availability.fixedAdjustmentAvailable;
  const price = effectivePrice(activeList(), state.chickenType);
  const source = pendingCapture?.reading?.source || state.liveSource;
  const sourceLabels = {
    manual: "Ingreso manual",
    ble: "Balanza minorista · BLE",
    serial: "Balanza minorista · Serial"
  };

  elements.adjustedWeight.textContent = values.hasReading ? values.readWeight.toFixed(3) : "---";
  elements.grossPreview.textContent = values.hasReading && calculationsAvailable
    ? formatWeight(values.grossWeight)
    : "--- kg";
  if (elements.tarePreview) {
    elements.tarePreview.textContent = formatWeight(values.tareWeight);
  }
  if (elements.tareDetail) {
    elements.tareDetail.textContent = `${values.trayCount} × ${Number(values.tray?.weight_kg || 0).toFixed(3)} kg por bandeja`;
  }
  elements.netPreview.textContent = values.hasReading && calculationsAvailable
    ? formatWeight(Math.max(values.netWeight, 0))
    : "--- kg";
  elements.netPreview.classList.toggle(
    "is-invalid",
    calculationsAvailable && values.readWeight > 0 && values.netWeight <= 0
  );
  elements.birdTotalPreview.textContent = values.trayCount === 0
    ? `${values.birds} ave${values.birds === 1 ? "" : "s"} · sin bandeja`
    : `${values.birds} ave${values.birds === 1 ? "" : "s"}`;
  elements.adjustmentReadingHint.textContent = !calculationsAvailable
    ? "Peso directo de balanza · ajuste no disponible"
    : values.appliesAdjustment
      ? "Peso directo de balanza · merma aplicada solo en cálculos"
      : "Peso directo de balanza · pollo beneficiado sin merma";
  elements.manualWeightTrigger.setAttribute(
    "aria-label",
    "Peso directo de la balanza. Toca para ingresar peso manual"
  );
  elements.weightSourceLabel.textContent = pendingCapture
    ? `${sourceLabels[source] || "Peso"} · capturado`
    : sourceLabels[source]
    || (availability.scaleState.status === "connected" ? "Esperando balanza" : "Sin lectura");
  elements.captureState.textContent = pendingCapture
    ? "Peso capturado"
    : availability.ready
    ? (source === "manual" ? "Peso manual listo" : "Peso estable")
    : !availability.fixedAdjustmentAvailable
      ? "Ajuste no disponible"
      : availability.isExpired
        ? "Lectura vencida"
        : state.liveReadingStatus === "unstable"
          ? "Peso inestable"
          : state.liveReadingStatus === "stale"
            ? "Lectura vencida"
            : availability.scaleState.status === "connected"
              ? "Esperando lectura"
              : "Sin conexión";
  elements.captureState.classList.toggle("is-captured", Boolean(pendingCapture));
  elements.captureWeight.classList.toggle("is-captured", Boolean(pendingCapture));
  const captureLocked = state.loading || state.lists.some((list) => list.saving);
  elements.captureWeight.disabled = captureLocked;
  elements.manualWeightTrigger.disabled = captureLocked || Boolean(pendingCapture);
  elements.openManualWeight.disabled = captureLocked || Boolean(pendingCapture);
  elements.captureWeight.title = pendingCapture
    ? `Registrar el peso capturado en la lista ${state.activeList + 1}`
    : availability.ready
      ? "Capturar el peso actual"
      : "Presiona para ver por qué la lectura todavía no puede capturarse";
  elements.captureWeight.lastChild.textContent = pendingCapture
    ? ` Registrar en lista ${state.activeList + 1}`
    : ` Capturar en lista ${state.activeList + 1}`;
  elements.captureWeight.setAttribute(
    "aria-label",
    pendingCapture
      ? `Registrar el peso capturado en la lista ${state.activeList + 1}`
      : `Capturar el peso actual en la lista ${state.activeList + 1}`
  );
  const liveAmount = calculationsAvailable && price && values.netWeight > 0
    ? roundMoney(values.netWeight * price.value)
    : null;
  if (RETAIL_STATION === "2") {
    const client = clientFor();
    const chickenType = selectedChickenType();
    const chickenName = chickenType?.name || "este producto";
    const priceSource = String(price?.source || "").toUpperCase();
    const usesClientPrice = priceSource === "CLIENTE" && Boolean(client);
    const priceDescription = priceSource === "MANUAL"
      ? "Precio cambiado en esta columna"
      : usesClientPrice
        ? `Tarifa propia de ${client.name}`
        : priceSource === "GENERAL"
          ? `Precio de la jornada de ${chickenName}`
          : "Precio vigente";
    elements.pricePreview.textContent = price
      ? `S/ ${formatMoneyValue(price.value)} por kg`
      : "S/ -- por kg";
    elements.priceSource.textContent = JOURNEY_PRICE_MANAGEMENT_ENABLED
      ? (price
        ? `${priceDescription} · toca aquí para cambiar la jornada`
        : `${client
          ? `Toca para configurar · ${client.name} no tiene precio de ${chickenName}`
          : `Toca para configurar · precio de la jornada de ${chickenName} no configurado`}`)
      : (price
        ? `${priceDescription} · consulta del precio vigente`
        : `Precio de la jornada de ${chickenName} no configurado`);
    elements.priceCard.disabled = !JOURNEY_PRICE_MANAGEMENT_ENABLED
      || state.loading
      || state.savingJourneyPrice
      || state.lists.some((list) => list.saving);
    elements.priceCard.setAttribute(
      "aria-label",
      JOURNEY_PRICE_MANAGEMENT_ENABLED
        ? (price
          ? `Precio asignado a esta columna: ${formatMoney(price.value)} por kilogramo, ${priceDescription}. Toca para cambiar únicamente el precio de la jornada`
          : `Esta columna no tiene precio de ${chickenName}. Toca para configurar el precio de la jornada`)
        : (price
          ? `Precio asignado a esta columna: ${formatMoney(price.value)} por kilogramo, ${priceDescription}. La edición de precios de jornada está desactivada en el servidor`
          : `Esta columna no tiene precio de ${chickenName}. La edición de precios de jornada está desactivada en el servidor`)
    );
    elements.weighingTotalPreview.textContent = liveAmount === null ? "S/ --" : formatMoney(liveAmount);
  } else {
    elements.pricePreview.textContent = liveAmount === null ? "S/ --" : formatMoney(liveAmount);
    elements.priceSource.textContent = price
      ? `S/ ${formatMoneyValue(price.value)} por kg · ${price.source === "MANUAL" ? "puntual" : price.source.toLowerCase()}`
      : (clientFor() ? "Precio del cliente no configurado" : "Asigna un precio a la lista");
  }
  elements.trayCountValue.textContent = values.trayCount;
  elements.trayCountLabel.textContent = values.trayCount === 0
    ? "sin bandejas"
    : `bandeja${values.trayCount === 1 ? "" : "s"}`;
  elements.trayCountTrigger.setAttribute("aria-label", values.trayCount === 0
    ? "Sin bandejas. Toca para cambiar la cantidad"
    : `${trayQuantityLabel(values.trayCount)}. Toca para cambiar la cantidad`);
  elements.birdsPerTrayValue.textContent = values.birdsPerTray;
  elements.birdsPerTrayLabel.textContent = `ave${values.birdsPerTray === 1 ? "" : "s"}`;
  elements.birdsPerTrayAccessibleLabel.textContent = values.trayCount === 0
    ? "Cantidad de aves sin bandeja"
    : "Aves por bandeja";
  elements.birdsPerTrayModalTitle.textContent = values.trayCount === 0
    ? "Cantidad de aves sin bandeja"
    : "Aves por bandeja";
  elements.birdsPerTrayOptions.setAttribute(
    "aria-label",
    values.trayCount === 0
      ? "Seleccionar cantidad de aves sin bandeja"
      : "Seleccionar aves por bandeja"
  );
  elements.birdsPerTrayTrigger.setAttribute(
    "aria-label",
    values.trayCount === 0
      ? `${values.birdsPerTray} ave${values.birdsPerTray === 1 ? "" : "s"} sin bandeja. Toca para cambiar`
      : `${values.birdsPerTray} ave${values.birdsPerTray === 1 ? "" : "s"} por bandeja. Toca para cambiar`
  );
  document.querySelectorAll("[data-retail-tray-option]").forEach((button) => {
    const selected = Number(button.dataset.retailTrayOption) === values.trayCount;
    button.classList.toggle("is-active", selected);
    button.setAttribute("aria-pressed", String(selected));
  });
  document.querySelectorAll("[data-retail-quick-tray-option]").forEach((button) => {
    const selected = Number(button.dataset.retailQuickTrayOption) === values.trayCount;
    button.classList.toggle("is-active", selected);
    button.setAttribute("aria-pressed", String(selected));
  });
  document.querySelectorAll("[data-retail-birds-per-tray-option]").forEach((button) => {
    const selected = Number(button.dataset.retailBirdsPerTrayOption) === values.birdsPerTray;
    button.classList.toggle("is-active", selected);
    button.setAttribute("aria-pressed", String(selected));
  });
  publishRetailCustomerDisplayState();
}

function ensureAdjustmentSelection() {
  const available = state.catalog.adjustments;
  const current = available.find((adjustment) => adjustment.code === state.adjustmentCode);
  if (current) return;

  const preferred = available.find((adjustment) => adjustment.is_default)
    || available[0];
  state.adjustmentCode = preferred?.code || null;
  state.sex = preferred?.sex || SEX_MALE;
}

function renderAdjustments() {
  elements.adjustments.hidden = false;
  if (RETAIL_STATION === "2") {
    syncStation2AdjustmentWithActiveList();
  } else {
    ensureAdjustmentSelection();
  }

  const processed = isProcessedChickenType();
  const available = RETAIL_STATION === "2"
    ? STATION_2_LIST_ADJUSTMENT_CODES
      .map((code, listIndex) => ({
        adjustment: state.catalog.adjustments.find((entry) => entry.code === code),
        listIndex: listIndex + 1
      }))
      .filter(({ adjustment }) => Boolean(adjustment))
    : state.catalog.adjustments
      .filter((adjustment) => adjustment.code !== RETAIL_TURKEY_CODE)
      .map((adjustment) => ({ adjustment, listIndex: null }));
  const adjustmentButtons = available.map(({ adjustment, listIndex }) => {
    const selected = !processed && adjustment.code === state.adjustmentCode;
    const listAttribute = Number.isInteger(listIndex)
      ? ` data-retail-list-adjustment="${listIndex}"`
      : "";
    return `
      <button type="button" data-retail-adjustment="${escapeHtml(adjustment.code)}"${listAttribute} class="${selected ? "is-active" : ""}" aria-pressed="${selected}">
        ${escapeHtml(adjustment.name)}
      </button>
    `;
  }).join("");
  const processedType = chickenTypeByCode(RETAIL_PROCESSED_CHICKEN_CODE);
  const processedButton = processedType
    ? `
      <button type="button" data-retail-processed="${escapeHtml(processedType.code)}"${RETAIL_STATION === "2" ? ` data-retail-list-processed="${STATION_2_PROCESSED_LIST_INDEX}"` : ""} class="is-processed ${processed ? "is-active" : ""}" aria-pressed="${processed}">
        ${escapeHtml(processedType.name)}
        <small>Sin merma</small>
      </button>
    `
    : "";

  const turkeyType = chickenTypeByCode(RETAIL_TURKEY_CODE);
  const turkeySelected = isTurkeyType();
  const turkeyButton = turkeyType
    ? `
      <button type="button" data-retail-turkey="${escapeHtml(turkeyType.code)}"${RETAIL_STATION === "2" ? ` data-retail-list-turkey="${STATION_2_TURKEY_LIST_INDEX}"` : ""} class="is-turkey ${turkeySelected ? "is-active" : ""}" aria-pressed="${turkeySelected}">
        ${escapeHtml(turkeyType.name)}
        <small>Merma propia</small>
      </button>
    `
    : "";

  elements.adjustments.innerHTML = RETAIL_STATION === "2"
    ? processedButton + adjustmentButtons + turkeyButton
    : turkeyButton + adjustmentButtons + processedButton;
}

function renderLists() {
  const current = activeList();
  const currentTotals = listTotals(current);

  elements.listsGrid.innerHTML = state.lists.map((list, listIndex) => {
    const fixedAdjustment = station2AdjustmentForList(listIndex);
    const processedColumn = isStation2ProcessedList(listIndex);
    const turkeyColumn = isStation2TurkeyList(listIndex);
    const processedType = processedColumn
      ? chickenTypeByCode(RETAIL_PROCESSED_CHICKEN_CODE)
      : null;
    const turkeyType = turkeyColumn
      ? chickenTypeByCode(RETAIL_TURKEY_CODE)
      : null;
    const totals = listTotals(list);
    const hasTurkey = list.items.some((item) => isTurkeyType(item.chickenTypeCode));
    const highlightForTurkey = turkeyColumn
      || hasTurkey
      || (listIndex === state.activeList && isTurkeyType());
    const operationLabel = list.operationType === OPERATION_RETURN ? "Devolución" : "Venta";
    const customerLabel = customerLabelFor(list);
    const headerTitle = processedType?.name || turkeyType?.name || fixedAdjustment?.name || customerLabel;
    const headerSubtitle = processedColumn
      ? `${customerLabel} · sin merma · ${totals.weighings} pesada${totals.weighings === 1 ? "" : "s"}`
      : turkeyColumn
      ? `${customerLabel} · merma propia · ${totals.weighings} pesada${totals.weighings === 1 ? "" : "s"}`
      : fixedAdjustment
      ? `${customerLabel} · ${totals.weighings} pesada${totals.weighings === 1 ? "" : "s"}`
      : `${totals.weighings} pesada${totals.weighings === 1 ? "" : "s"} · ${trayQuantityLabel(totals.trays)}`;
    const rows = list.items.length
      ? newestRecordsFirst(list.items).map((item) => {
        const selected = state.selectedItem?.listIndex === listIndex && state.selectedItem?.id === item.id;
        const amount = lineAmount(list, item) || 0;
        const signedAmount = list.operationType === OPERATION_RETURN ? -amount : amount;
        return `
          <tr class="rd-list-row ${selected ? "is-selected" : ""}" data-retail-item="${listIndex}:${escapeHtml(item.id)}" tabindex="0" aria-selected="${selected}">
            <td>${escapeHtml(item.chickenShortName || item.chickenTypeName || "Pollo")}<small>${escapeHtml(item.adjustmentName || item.adjustmentCode)}</small></td>
            <td>${Number(item.trayCount) === 0 ? '<span class="rd-no-trays">Sin bandeja</span>' : item.trayCount}</td>
            <td>${item.birds}</td>
            <td>${Number(item.readWeight || 0).toFixed(3)}<small>${formatMoney(signedAmount)}</small></td>
          </tr>
        `;
      }).join("")
      : '<tr><td colspan="4"><div class="rd-empty-list">Selecciona esta lista y captura un peso.</div></td></tr>';

    return `
      <article class="rd-list-card ${LIST_CLASSES[listIndex]} ${highlightForTurkey ? "is-turkey-list" : ""} ${listIndex === state.activeList ? "is-active" : ""} ${list.saving ? "is-saving" : ""}" data-retail-list="${listIndex}" role="button" tabindex="0" aria-pressed="${listIndex === state.activeList}">
        <header class="rd-list-head">
          <span class="rd-list-number">${listIndex + 1}</span>
          <span class="rd-list-client"><strong>${escapeHtml(headerTitle)}</strong><small>${escapeHtml(headerSubtitle)}</small></span>
          <span class="rd-list-operation ${list.operationType === OPERATION_RETURN ? "is-return" : ""}">${operationLabel}</span>
        </header>
        <div class="rd-list-table-wrap">
          <table class="rd-list-table">
            <thead><tr><th>Tipo</th><th>Band.</th><th>Aves</th><th>P. leído</th></tr></thead>
            <tbody>${rows}</tbody>
          </table>
        </div>
        <footer class="rd-list-foot">
          <span>Peso neto<b>${formatWeight(totals.net)}</b></span>
          <strong>${operationLabel}<b>${formatMoney(totals.amount)}</b></strong>
        </footer>
      </article>
    `;
  }).join("");

  elements.activeListNumber.textContent = state.activeList + 1;
  elements.totalWeighings.textContent = currentTotals.weighings;
  elements.totalTrays.textContent = currentTotals.trays;
  elements.totalBirds.textContent = currentTotals.birds;
  elements.totalNet.textContent = formatWeight(currentTotals.net);
  elements.totalAmount.textContent = formatMoney(currentTotals.amount);
  const missingPrices = missingPriceTypes(current);
  const publicSale = isPublicSale(current);
  elements.saveDispatch.disabled = state.loading
    || current.saving
    || !current.items.length
    || (!current.clientId && !publicSale);
  elements.saveDispatch.title = !current.clientId && !publicSale
    ? "Asigna un cliente antes de grabar."
    : (missingPrices.length
      ? (publicSale
        ? "Configura un precio general vigente antes de grabar."
        : "Configura en Directorio un precio base vigente del cliente antes de grabar.")
      : (publicSale ? `Grabar como ${PUBLIC_SALE_LABEL}` : "Grabar la lista activa"));
  elements.assignPrice.disabled = state.loading
    || state.savingJourneyPrice
    || current.saving;
  elements.assignPrice.title = "Cambia únicamente el precio de esta columna para el ticket actual.";
  elements.removeWeighing.disabled = current.saving
    || !state.selectedItem
    || state.selectedItem.listIndex !== state.activeList;

  document.querySelectorAll("[data-retail-operation]").forEach((button) => {
    const selected = button.dataset.retailOperation === current.operationType;
    button.classList.toggle("is-active", selected);
    button.setAttribute("aria-pressed", String(selected));
  });

  document.querySelectorAll("[data-retail-add-list]").forEach((button) => {
    const listIndex = Number(button.dataset.retailAddList);
    const selected = listIndex === state.activeList;
    button.classList.toggle("is-active", selected);
    button.setAttribute("aria-pressed", String(selected));
  });

  const activeFixedAdjustment = station2AdjustmentForList(state.activeList);
  if (RETAIL_STATION === "2" && elements.listSelectionHint) {
    elements.listSelectionHint.textContent = isStation2ProcessedList()
      ? "Columna activa: Pollo beneficiado sin merma."
      : isStation2TurkeyList()
        ? "Columna activa: Pavo con merma independiente."
      : activeFixedAdjustment
        ? `Pollo pelado · columna activa: ${activeFixedAdjustment.name}.`
      : "Columna activa sin presentación disponible.";
  }
}

function renderAll() {
  syncStation2ChickenTypeWithActiveList();
  syncStation2AdjustmentWithActiveList();
  renderAdjustments();
  renderWeightPreview();
  renderLists();
}

function selectList(index) {
  const nextIndex = Number(index);
  if (!Number.isInteger(nextIndex) || nextIndex < 0 || nextIndex >= LIST_COUNT) return;
  if (state.lists.some((list) => list.saving)) return;

  if (nextIndex !== state.activeList) {
    state.pendingCapture = null;
  }
  state.activeList = nextIndex;
  syncStation2ChickenTypeWithActiveList();
  syncStation2AdjustmentWithActiveList();
  state.selectedItem = null;
  renderAll();
  const fixedAdjustment = station2AdjustmentForList(nextIndex);
  setMessage(isStation2ProcessedList(nextIndex)
    ? "Pollo beneficiado activo en su columna; no se aplicará merma."
    : isStation2TurkeyList(nextIndex)
      ? "Pavo activo en su columna; se aplicará su merma independiente."
    : fixedAdjustment
      ? `Pollo pelado · ${fixedAdjustment.name} activo; se aplicará la merma configurada.`
      : `Lista ${nextIndex + 1} activa.`);
}

function captureWeight(options = {}) {
  const addImmediately = options?.addImmediately === true;
  const pendingCapture = activePendingCapture();
  if (pendingCapture) {
    addWeighingToList(pendingCapture.listIndex, pendingCapture.reading);
    return;
  }

  const availability = liveReadingAvailability();
  if (!availability.fixedAdjustmentAvailable) {
    const expectedCode = STATION_2_LIST_ADJUSTMENT_CODES[state.activeList - 1] || "NO DEFINIDA";
    return showCaptureIssue({
      title: "La presentación fija no está disponible",
      message: "No se agregó la pesada porque falta la presentación asignada a esta columna.",
      details: [
        {
          label: "Presentación esperada",
          value: expectedCode.replaceAll("_", " ").toLocaleLowerCase("es")
        },
        { label: "Catálogo", value: "La estación no recibió esta presentación como activa." }
      ],
      help: "Recarga la pantalla. Si continúa igual, revisa los ajustes de Minorista 2 antes de volver a capturar."
    });
  }
  if (!availability.ready) {
    renderWeightPreview();
    return showCaptureIssue(unavailableReadingPresentation(availability));
  }

  const scaleState = availability.scaleState;
  const isPhysical = availability.isPhysical;
  const connectionMode = availability.source === "ble" ? "BLUETOOTH" : "SERIAL";
  const capturedReading = {
    readWeight: roundWeight(availability.weight),
    source: availability.source,
    readingId: availability.readingId,
    readingAt: availability.readingAt,
    weighedAt: availability.readingAt,
    raw: isPhysical ? String(scaleState.readingRaw || state.liveRaw || "") : null,
    device: isPhysical ? String(scaleState.deviceName || "") : null,
    mode: isPhysical ? connectionMode : "MANUAL",
    scaleReading: isPhysical
      ? {
          raw_frame: String(scaleState.readingRaw || state.liveRaw || ""),
          connection_mode: connectionMode,
          device_name: String(scaleState.deviceName || "") || null,
          captured_at: availability.readingAt
        }
      : null
  };

  if (addImmediately) {
    addWeighingToList(state.activeList, capturedReading);
    return;
  }

  state.pendingCapture = {
    listIndex: state.activeList,
    reading: capturedReading
  };
  renderAll();
  setMessage(
    `${formatWeight(capturedReading.readWeight)} capturado para la lista ${state.activeList + 1}. Presiona Registrar para agregar la pesada.`
  );
}

function addWeighingToList(listIndex, capturedReading) {
  const targetIndex = Number(listIndex);
  const target = state.lists[targetIndex];
  const values = previewValues(capturedReading?.readWeight);
  const chickenType = selectedChickenType();

  if (!target || target.saving) return;
  if (!capturedReading || !Number.isFinite(capturedReading.readWeight) || capturedReading.readWeight <= 0) {
    return showCaptureIssue({
      title: "El peso leído no es válido",
      message: "No se agregó la pesada porque el valor recibido no es mayor que cero.",
      details: [{ label: "Peso recibido", value: formatWeight(capturedReading?.readWeight) }],
      help: "Coloca el producto en la balanza o ingresa un peso manual mayor que cero y vuelve a intentar."
    });
  }
  if (!values.tray || !values.adjustment || !chickenType) {
    return showCaptureIssue({
      title: "Faltan datos del catálogo minorista",
      message: "No se agregó la pesada porque uno o más datos seleccionados ya no están disponibles.",
      details: [
        { label: "Tipo de pollo", value: chickenType?.name || "No disponible" },
        { label: "Tipo de bandeja", value: values.tray?.name || "No disponible" },
        { label: "Presentación", value: values.adjustment?.name || "No disponible" }
      ],
      help: "Recarga la pantalla para actualizar los catálogos. La lectura no se guardará hasta que todos los datos estén disponibles."
    });
  }
  if (!Number.isInteger(values.trayCount) || values.trayCount < 0) {
    return showCaptureIssue({
      title: "La cantidad de bandejas no es válida",
      message: "No se agregó la pesada porque la cantidad de bandejas debe ser un entero mayor o igual que cero.",
      details: [{ label: "Cantidad recibida", value: String(values.trayCount) }],
      help: "Selecciona nuevamente la cantidad de bandejas y vuelve a capturar."
    });
  }
  if (
    !Number.isInteger(values.birdsPerTray)
    || values.birdsPerTray < 1
    || values.birdsPerTray > MAX_RETAIL_BIRD_QUANTITY
  ) {
    const birdLabel = values.trayCount === 0 ? "Cantidad de aves" : "Aves por bandeja";
    return showCaptureIssue({
      title: "La cantidad de aves no es válida",
      message: `No se agregó la pesada porque ${birdLabel.toLocaleLowerCase("es")} debe estar entre 1 y ${MAX_RETAIL_BIRD_QUANTITY}.`,
      details: [{ label: birdLabel, value: String(values.birdsPerTray) }],
      help: "Selecciona nuevamente la cantidad de aves y vuelve a capturar."
    });
  }
  if (values.netWeight <= 0) {
    return showCaptureIssue({
      title: "La tara iguala o supera el peso",
      message: "No se agregó la pesada porque el peso neto resultante no es mayor que cero.",
      details: [
        { label: "Peso leído", value: formatWeight(values.readWeight) },
        { label: "Peso con ajuste", value: formatWeight(values.grossWeight) },
        { label: "Tara de bandejas", value: formatWeight(values.tareWeight) },
        { label: "Peso neto resultante", value: formatWeight(values.netWeight) }
      ],
      help: "Verifica el peso leído, el tipo y la cantidad de bandejas; corrige el dato que corresponda y vuelve a capturar."
    });
  }

  target.items.push({
    id: createDraftId(),
    chickenTypeCode: chickenType.code,
    chickenTypeName: chickenType.name,
    chickenShortName: chickenType.name.replace(/^Pollo\s+/i, ""),
    adjustmentCode: values.adjustment.code,
    adjustmentName: isProcessedChickenType(chickenType.code)
      ? "Sin merma"
      : isTurkeyType(chickenType.code)
        ? "Pavo · merma propia"
      : values.adjustment.name,
    chickenSex: values.adjustment.sex,
    presentation: values.adjustment.presentation,
    adjustmentGrams: values.adjustmentGrams,
    totalAdjustmentGrams: values.totalAdjustmentGrams,
    trayTypeCode: values.tray.code,
    trayTypeName: values.tray.name,
    trayCount: values.trayCount,
    birdsPerTray: values.birdsPerTray,
    birds: values.birds,
    readWeight: capturedReading.readWeight,
    grossWeight: values.grossWeight,
    tareWeight: values.tareWeight,
    netWeight: values.netWeight,
    weightSource: capturedReading.source === "manual"
      ? "MANUAL"
      : (state.catalog.scale?.code || "BALANZA_MINORISTA"),
    weighedAt: capturedReading.weighedAt,
    readingId: capturedReading.readingId,
    readingAt: capturedReading.readingAt,
    raw: capturedReading.raw,
    device: capturedReading.device,
    mode: capturedReading.mode,
    scaleReading: capturedReading.scaleReading
  });

  state.activeList = targetIndex;
  state.selectedItem = { listIndex: targetIndex, id: target.items.at(-1).id };
  state.pendingCapture = null;
  if (capturedReading.source === "manual") {
    state.scale.clearReading();
    elements.rawWeightInput.value = "";
  } else {
    elements.rawWeightInput.value = Number(state.liveWeight || 0).toFixed(3);
  }
  persistLists();
  renderAll();
  setMessage(`Pesada agregada a la lista ${targetIndex + 1}.`);
}

function openRemoveWeighingModal() {
  const selected = state.selectedItem;
  if (!selected || selected.listIndex !== state.activeList) return;

  const list = activeList();
  const item = list.items.find((entry) => entry.id === selected.id);
  if (!item) {
    state.selectedItem = null;
    renderAll();
    return;
  }

  const price = effectivePrice(list, item.chickenTypeCode)?.value;
  const amount = lineAmount(list, item);
  const signedAmount = amount === null
    ? null
    : (list.operationType === OPERATION_RETURN ? -amount : amount);
  const operationLabel = list.operationType === OPERATION_RETURN ? "Devolución" : "Venta";
  const trayLabel = Number(item.trayCount) === 0
    ? "Sin bandejas"
    : `${trayQuantityLabel(item.trayCount)} · ${item.trayTypeName || item.trayTypeCode || "Tipo no indicado"}`;
  const sourceLabel = item.weightSource === "MANUAL" ? "Ingreso manual" : "Balanza";

  elements.removeWeighingPreview.innerHTML = `
    <div class="rd-remove-preview-heading">
      <span>Lista ${selected.listIndex + 1}</span>
      <strong>${escapeHtml(operationLabel)}</strong>
    </div>
    <dl>
      <div><dt>Producto</dt><dd>${escapeHtml(item.chickenTypeName || item.chickenShortName || item.chickenTypeCode || "Pollo")}</dd></div>
      <div><dt>Presentación</dt><dd>${escapeHtml(item.adjustmentName || item.adjustmentCode || "Sin presentación")}</dd></div>
      <div><dt>Bandejas</dt><dd>${escapeHtml(trayLabel)}</dd></div>
      <div><dt>Aves</dt><dd>${Number(item.birds || 0)}</dd></div>
      <div><dt>Peso leído</dt><dd>${Number(item.readWeight || 0).toFixed(3)} kg<small>${escapeHtml(sourceLabel)}</small></dd></div>
      <div><dt>Peso bruto</dt><dd>${Number(item.grossWeight || 0).toFixed(3)} kg</dd></div>
      <div><dt>Tara total</dt><dd>${Number(item.tareWeight || 0).toFixed(3)} kg</dd></div>
      <div class="is-emphasis"><dt>Peso neto</dt><dd>${Number(item.netWeight || 0).toFixed(3)} kg</dd></div>
      <div><dt>Precio por kg</dt><dd>${Number.isFinite(price) ? formatMoney(price) : "Sin precio"}</dd></div>
      <div class="is-emphasis"><dt>Importe</dt><dd>${signedAmount === null ? "Sin calcular" : formatMoney(signedAmount)}</dd></div>
    </dl>
  `;
  openModal(elements.removeWeighingModal);
}

function confirmRemoveSelectedWeighing() {
  const selected = state.selectedItem;
  if (!selected || selected.listIndex !== state.activeList) {
    closeModal(elements.removeWeighingModal);
    return;
  }

  const list = activeList();
  if (list.saving) return;
  const index = list.items.findIndex((item) => item.id === selected.id);
  if (index < 0) {
    state.selectedItem = null;
    closeModal(elements.removeWeighingModal);
    renderAll();
    return;
  }

  list.items.splice(index, 1);
  state.selectedItem = null;
  closeModal(elements.removeWeighingModal);
  persistLists();
  renderAll();
  setMessage("Pesada retirada de la lista activa.");
}

function retailModals() {
  return [
    elements.errorModal,
    elements.trayCountModal,
    elements.birdsPerTrayModal,
    elements.removeWeighingModal,
    elements.clientModal,
    elements.deliveryModal,
    elements.settingsModal
  ].filter(Boolean);
}

function hasOpenRetailModal() {
  return retailModals().some((modal) => !modal.hidden);
}

function openModal(modal) {
  if (!modal) return;
  modalFocusOrigins.set(modal.id, document.activeElement);
  modal.hidden = false;
  elements.station.inert = true;
  elements.station.setAttribute("aria-hidden", "true");
  const focusTarget = modal.querySelector("input:not([disabled]), select:not([disabled]), button:not([disabled])");
  focusTarget?.focus();
}

function closeModal(modal) {
  if (!modal) return;
  if (touchKeyboardState.target && modal.contains(touchKeyboardState.target)) {
    closeTouchKeyboard(true);
  }
  modal.hidden = true;
  if (!hasOpenRetailModal()) {
    elements.station.inert = false;
    elements.station.removeAttribute("aria-hidden");
  }
  const origin = modalFocusOrigins.get(modal.id);
  modalFocusOrigins.delete(modal.id);
  origin?.focus?.();
}

function updateTouchKeyboardValue() {
  const target = touchKeyboardState.target;
  if (!target || !elements.touchKeyboardValue) return;
  const value = touchKeyboardState.mode === "text" ? target.value : touchKeyboardState.buffer;
  elements.touchKeyboardValue.textContent = value || target.placeholder || "Campo vacío";
}

function renderTouchKeyboard() {
  if (!elements.touchKeyboardKeys) return;

  if (touchKeyboardState.mode !== "text") {
    elements.touchKeyboardKeys.setAttribute("aria-label", "Teclado numérico táctil");
    const decimalKey = touchKeyboardState.mode === "decimal"
      ? '<button type="button" data-retail-keyboard-key=".">,</button>'
      : '<button type="button" class="is-disabled" disabled aria-label="Decimales no permitidos">,</button>';
    elements.touchKeyboardKeys.className = "rd-touch-keyboard-keys is-numeric";
    elements.touchKeyboardKeys.innerHTML = `
      <div class="rd-touch-keyboard-row">
        ${["7", "8", "9"].map((key) => `<button type="button" data-retail-keyboard-key="${key}">${key}</button>`).join("")}
      </div>
      <div class="rd-touch-keyboard-row">
        ${["4", "5", "6"].map((key) => `<button type="button" data-retail-keyboard-key="${key}">${key}</button>`).join("")}
      </div>
      <div class="rd-touch-keyboard-row">
        ${["1", "2", "3"].map((key) => `<button type="button" data-retail-keyboard-key="${key}">${key}</button>`).join("")}
      </div>
      <div class="rd-touch-keyboard-row">
        <button type="button" data-retail-keyboard-key="0">0</button>
        <button type="button" data-retail-keyboard-key="00">00</button>
        ${decimalKey}
      </div>
    `;
    return;
  }

  const lettersOnly = touchKeyboardState.layout === "letters";
  const rows = lettersOnly
    ? [
      ["Q", "W", "E", "R", "T", "Y", "U", "I", "O", "P"],
      ["A", "S", "D", "F", "G", "H", "J", "K", "L", "Ñ"],
      ["Z", "X", "C", "V", "B", "N", "M"],
      ["Á", "É", "Í", "Ó", "Ú", "Ü"]
    ]
    : [
      ["1", "2", "3", "4", "5", "6", "7", "8", "9", "0"],
      ["Q", "W", "E", "R", "T", "Y", "U", "I", "O", "P"],
      ["A", "S", "D", "F", "G", "H", "J", "K", "L", "Ñ"],
      ["Z", "X", "C", "V", "B", "N", "M"],
      ["Á", "É", "Í", "Ó", "Ú", "Ü", "-", "/", "."]
    ];
  const shiftRowIndex = lettersOnly ? 2 : 3;
  const caseKey = (key) => touchKeyboardState.uppercase ? key : key.toLocaleLowerCase("es");
  elements.touchKeyboardKeys.setAttribute("aria-label", lettersOnly ? "Teclado táctil de letras" : "Teclado español táctil");
  elements.touchKeyboardKeys.className = `rd-touch-keyboard-keys is-text${lettersOnly ? " is-letters-only" : ""}`;
  elements.touchKeyboardKeys.innerHTML = rows.map((row, index) => `
    <div class="rd-touch-keyboard-row ${index === shiftRowIndex ? "is-short" : ""}">
      ${index === shiftRowIndex ? `<button type="button" class="is-shift ${touchKeyboardState.uppercase ? "is-active" : ""}" data-retail-keyboard-action="shift" aria-pressed="${touchKeyboardState.uppercase}">Mayús</button>` : ""}
      ${row.map((key) => `<button type="button" data-retail-keyboard-key="${escapeHtml(caseKey(key))}">${escapeHtml(caseKey(key))}</button>`).join("")}
    </div>
  `).join("") + `
    <div class="rd-touch-keyboard-row">
      <button type="button" class="is-space" data-retail-keyboard-key=" ">Espacio</button>
    </div>
  `;
}

function normalizedTouchKeyboardValue() {
  let normalized = touchKeyboardState.buffer.endsWith(".")
    ? touchKeyboardState.buffer.slice(0, -1)
    : touchKeyboardState.buffer;
  if (
    normalized !== ""
    && touchKeyboardState.mode === "decimal"
    && Number.isInteger(touchKeyboardState.decimalPlaces)
    && Number.isFinite(Number(normalized))
  ) {
    normalized = Number(normalized).toFixed(touchKeyboardState.decimalPlaces);
  }
  return normalized;
}

function openTouchKeyboard(input, options = {}) {
  if (!input || input.disabled || touchKeyboardState.suppressOpen || !elements.touchKeyboard) return;

  const mode = input.dataset.retailKeyboard;
  if (!['text', 'decimal', 'integer'].includes(mode)) return;

  touchKeyboardState.target?.setAttribute("aria-expanded", "false");
  touchKeyboardState.focusOrigin = input.hidden ? document.activeElement : input;
  touchKeyboardState.target = input;
  touchKeyboardState.initialValue = input.value;
  touchKeyboardState.buffer = input.value;
  touchKeyboardState.mode = mode;
  touchKeyboardState.layout = mode === "text"
    ? input.dataset.retailKeyboardLayout || "default"
    : "default";
  touchKeyboardState.acceptHandler = typeof options.acceptHandler === "function"
    ? options.acceptHandler
    : null;
  touchKeyboardState.lockStation = Boolean(options.lockStation);
  const step = String(input.getAttribute("step") || "");
  const stepMatch = /^\d+\.(\d+)$/.exec(step);
  touchKeyboardState.decimalPlaces = mode === "decimal" && stepMatch
    ? stepMatch[1].length
    : null;
  touchKeyboardState.uppercase = true;
  touchKeyboardState.replaceOnNextKey = mode !== "text";
  input.setAttribute("aria-expanded", "true");
  input.setAttribute("aria-controls", "retailTouchKeyboard");
  elements.touchKeyboardTitle.textContent = input.dataset.retailKeyboardLabel || "Ingresar valor";
  renderTouchKeyboard();
  setTouchKeyboardBusy(false);
  updateTouchKeyboardValue();
  elements.touchKeyboard.hidden = false;
  elements.touchKeyboard.setAttribute("aria-hidden", "false");
  elements.touchKeyboard.classList.toggle("is-numeric-entry", mode !== "text");
  const isClientSearch = input === elements.clientSearch;
  elements.touchKeyboard.classList.toggle("is-client-search", isClientSearch);
  document.body.classList.add("has-retail-touch-keyboard");
  document.body.classList.toggle("has-retail-client-keyboard", isClientSearch);
  if (touchKeyboardState.lockStation && !hasOpenRetailModal()) {
    elements.station.inert = true;
    elements.station.setAttribute("aria-hidden", "true");
  }
  elements.touchKeyboard
    .querySelector('[data-retail-keyboard-action="cancel"]')
    ?.focus({ preventScroll: true });
}

function closeTouchKeyboard(commit = true) {
  if (!elements.touchKeyboard || elements.touchKeyboard.hidden) return;
  const target = touchKeyboardState.target;
  const focusOrigin = touchKeyboardState.focusOrigin;
  const unlockStation = touchKeyboardState.lockStation;

  if (!commit && target) {
    target.value = touchKeyboardState.initialValue;
    target.dispatchEvent(new Event("input", { bubbles: true }));
  }
  if (commit && target) {
    if (touchKeyboardState.mode !== "text") {
      target.value = normalizedTouchKeyboardValue();
      target.dispatchEvent(new Event("input", { bubbles: true }));
    }
    target.dispatchEvent(new Event("change", { bubbles: true }));
  }

  setTouchKeyboardBusy(false);
  elements.touchKeyboard.hidden = true;
  elements.touchKeyboard.setAttribute("aria-hidden", "true");
  elements.touchKeyboard.classList.remove("is-numeric-entry", "is-client-search");
  document.body.classList.remove("has-retail-touch-keyboard");
  document.body.classList.remove("has-retail-client-keyboard");
  target?.setAttribute("aria-expanded", "false");
  touchKeyboardState.target = null;
  touchKeyboardState.initialValue = "";
  touchKeyboardState.buffer = "";
  touchKeyboardState.decimalPlaces = null;
  touchKeyboardState.layout = "default";
  touchKeyboardState.replaceOnNextKey = false;
  touchKeyboardState.acceptHandler = null;
  touchKeyboardState.lockStation = false;
  touchKeyboardState.focusOrigin = null;
  touchKeyboardState.suppressOpen = true;
  if (unlockStation && !hasOpenRetailModal()) {
    elements.station.inert = false;
    elements.station.removeAttribute("aria-hidden");
  }
  focusOrigin?.focus?.({ preventScroll: true });
  queueMicrotask(() => {
    touchKeyboardState.suppressOpen = false;
  });
}

function setTouchKeyboardBusy(isBusy) {
  touchKeyboardState.accepting = Boolean(isBusy);
  elements.touchKeyboard?.querySelectorAll("button").forEach((button) => {
    button.disabled = touchKeyboardState.accepting || button.classList.contains("is-disabled");
  });
}

function trapTabWithin(container, event) {
  if (!container) return false;

  const focusable = [...container.querySelectorAll(
    'button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
  )].filter((element) => !element.hidden);
  if (!focusable.length) return false;

  const first = focusable[0];
  const last = focusable.at(-1);
  if (!container.contains(document.activeElement)) {
    event.preventDefault();
    (event.shiftKey ? last : first).focus();
    return true;
  }

  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
    return true;
  }

  if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
    return true;
  }

  return false;
}

function setTouchKeyboardInputValue(value) {
  const target = touchKeyboardState.target;
  if (!target) return;
  touchKeyboardState.buffer = value;
  if (touchKeyboardState.mode !== "text" && value.endsWith(".")) {
    updateTouchKeyboardValue();
    return;
  }
  target.value = value;
  target.dispatchEvent(new Event("input", { bubbles: true }));
  updateTouchKeyboardValue();
}

function appendTouchKeyboardKey(key) {
  const target = touchKeyboardState.target;
  if (!target) return;

  if (touchKeyboardState.mode !== "text") {
    const current = touchKeyboardState.replaceOnNextKey ? "" : touchKeyboardState.buffer;
    touchKeyboardState.replaceOnNextKey = false;
    if (key === "." && touchKeyboardState.mode !== "decimal") return;
    if (key === "." && current.includes(".")) return;
    let acceptedKey = key;
    if (
      key !== "."
      && current.includes(".")
      && Number.isInteger(touchKeyboardState.decimalPlaces)
    ) {
      const decimalsUsed = current.split(".")[1]?.length || 0;
      const remaining = touchKeyboardState.decimalPlaces - decimalsUsed;
      if (remaining <= 0) return;
      acceptedKey = key.slice(0, remaining);
    }
    const next = acceptedKey === "." && !current ? "0." : `${current}${acceptedKey}`;
    if (next.length <= 16) setTouchKeyboardInputValue(next);
    return;
  }

  const current = touchKeyboardState.buffer;
  const next = `${current}${key}`;
  const maximum = target.maxLength > 0 ? target.maxLength : 120;
  if (next.length > maximum) return;
  setTouchKeyboardInputValue(next);
}

function backspaceTouchKeyboardInput() {
  const target = touchKeyboardState.target;
  if (!target) return;
  const current = touchKeyboardState.buffer;

  if (touchKeyboardState.mode !== "text") {
    touchKeyboardState.replaceOnNextKey = false;
    setTouchKeyboardInputValue(current.slice(0, -1));
    return;
  }

  setTouchKeyboardInputValue(current.slice(0, -1));
}

async function handleTouchKeyboardAction(action) {
  if (touchKeyboardState.accepting) return;

  if (action === "accept") {
    const target = touchKeyboardState.target;
    const acceptHandler = touchKeyboardState.acceptHandler;
    const value = normalizedTouchKeyboardValue();
    setTouchKeyboardBusy(true);
    try {
      const accepted = await acceptHandler?.(value);
      if (accepted === false) return;
      if (touchKeyboardState.target !== target || elements.touchKeyboard?.hidden) return;
      return closeTouchKeyboard(true);
    } finally {
      if (touchKeyboardState.target === target && !elements.touchKeyboard?.hidden) {
        setTouchKeyboardBusy(false);
      }
    }
  }
  if (action === "cancel") return closeTouchKeyboard(false);
  if (action === "clear") {
    touchKeyboardState.replaceOnNextKey = false;
    return setTouchKeyboardInputValue("");
  }
  if (action === "backspace") return backspaceTouchKeyboardInput();
  if (action === "shift") {
    touchKeyboardState.uppercase = !touchKeyboardState.uppercase;
    renderTouchKeyboard();
  }
}

function defaultTypographyValues() {
  return Object.fromEntries(
    TYPOGRAPHY_CONTROLS.map((control) => [control.variable, control.defaultValue])
  );
}

function typographyControl(variable) {
  return TYPOGRAPHY_CONTROLS.find((control) => control.variable === variable) || null;
}

function normalizeTypographyValue(control, value) {
  if ((typeof value !== "number" && typeof value !== "string") || String(value).trim() === "") {
    return control.defaultValue;
  }
  const numericValue = Number(value);
  if (!Number.isFinite(numericValue)) return control.defaultValue;

  const steppedValue = Math.round(numericValue / control.step) * control.step;
  return Math.min(control.max, Math.max(control.min, steppedValue));
}

function persistTypography() {
  try {
    localStorage.setItem(TYPOGRAPHY_STORAGE_KEY, JSON.stringify({
      version: 1,
      values: Object.fromEntries(TYPOGRAPHY_CONTROLS.map((control) => [
        control.variable,
        normalizeTypographyValue(control, state.typography[control.variable])
      ]))
    }));
  } catch {
    // La vista previa sigue funcionando aunque el navegador bloquee localStorage.
  }
}

function restoreTypography() {
  const defaults = defaultTypographyValues();

  try {
    const stored = JSON.parse(localStorage.getItem(TYPOGRAPHY_STORAGE_KEY));
    if (!stored || stored.version !== 1 || !stored.values || typeof stored.values !== "object") {
      return defaults;
    }

    return Object.fromEntries(TYPOGRAPHY_CONTROLS.map((control) => [
      control.variable,
      Object.hasOwn(stored.values, control.variable)
        ? normalizeTypographyValue(control, stored.values[control.variable])
        : control.defaultValue
    ]));
  } catch {
    try {
      localStorage.removeItem(TYPOGRAPHY_STORAGE_KEY);
    } catch {
      // El almacenamiento no es indispensable para utilizar la estación.
    }
    return defaults;
  }
}

function applyTypographyValue(variable, value) {
  const control = typographyControl(variable);
  if (!control) return;

  const normalized = normalizeTypographyValue(control, value);
  state.typography[variable] = normalized;
  document.documentElement.style.setProperty(variable, `${normalized}px`);
}

function applyTypography() {
  TYPOGRAPHY_CONTROLS.forEach((control) => {
    applyTypographyValue(control.variable, state.typography[control.variable]);
  });
}

function renderTypographyControls() {
  if (!elements.typographyControls) return;

  elements.typographyControls.innerHTML = TYPOGRAPHY_GROUPS.map((group, groupIndex) => `
    <section class="rd-typography-group" aria-labelledby="retailTypographyGroup${groupIndex}">
      <h3 id="retailTypographyGroup${groupIndex}">${escapeHtml(group.label)}</h3>
      ${group.controls.map((control, controlIndex) => {
        const inputId = `retailTypographyInput${groupIndex}-${controlIndex}`;
        const value = state.typography[control.variable];
        return `
          <label class="rd-typography-control" for="${inputId}">
            <span>${escapeHtml(control.label)}</span>
            <div class="rd-typography-stepper">
              <button type="button" data-typography-step="-1" data-typography-variable="${control.variable}" aria-label="Disminuir ${escapeHtml(control.label)}">&minus;</button>
              <input id="${inputId}" type="number" min="${control.min}" max="${control.max}" step="${control.step}" value="${value}" inputmode="none" readonly data-retail-keyboard="integer" data-retail-keyboard-label="${escapeHtml(control.label)} en píxeles" data-typography-variable="${control.variable}" aria-label="${escapeHtml(control.label)} en píxeles">
              <button type="button" data-typography-step="1" data-typography-variable="${control.variable}" aria-label="Aumentar ${escapeHtml(control.label)}">&plus;</button>
            </div>
          </label>
        `;
      }).join("")}
    </section>
  `).join("") + '<p class="rd-typography-saved-note" role="status">Guardado automáticamente en este navegador</p>';
}

function syncTypographyInputs() {
  elements.typographyControls?.querySelectorAll("input[data-typography-variable]").forEach((input) => {
    const control = typographyControl(input.dataset.typographyVariable);
    if (!control) return;
    input.value = normalizeTypographyValue(control, state.typography[control.variable]);
  });
}

function updateTypographyFromInput(input, commit = false) {
  const control = typographyControl(input.dataset.typographyVariable);
  if (!control) return;

  const rawValue = String(input.value).trim();
  if (!rawValue || !Number.isFinite(Number(rawValue))) {
    if (commit) input.value = state.typography[control.variable];
    return;
  }

  const value = normalizeTypographyValue(control, rawValue);
  applyTypographyValue(control.variable, value);
  persistTypography();
  if (commit) input.value = value;
}

function stepTypography(button) {
  const control = typographyControl(button.dataset.typographyVariable);
  if (!control) return;

  const direction = Number(button.dataset.typographyStep);
  if (direction !== -1 && direction !== 1) return;

  const value = normalizeTypographyValue(
    control,
    Number(state.typography[control.variable]) + direction * control.step
  );
  applyTypographyValue(control.variable, value);
  syncTypographyInputs();
  persistTypography();
}

function openTypographyDrawer() {
  if (!elements.typographyDrawer) return;
  closeModal(elements.settingsModal);
  elements.typographyDrawer.hidden = false;
  elements.typographyDrawer.setAttribute("aria-hidden", "false");
  elements.openTypography?.setAttribute("aria-expanded", "true");
  elements.typographyClose?.focus();
}

function closeTypographyDrawer() {
  if (!elements.typographyDrawer || elements.typographyDrawer.hidden) return;
  if (touchKeyboardState.target && elements.typographyDrawer.contains(touchKeyboardState.target)) {
    closeTouchKeyboard(true);
  }
  elements.typographyDrawer.hidden = true;
  elements.typographyDrawer.setAttribute("aria-hidden", "true");
  elements.openTypography?.setAttribute("aria-expanded", "false");
  elements.openSettings?.focus();
}

function resetTypography() {
  state.typography = defaultTypographyValues();
  applyTypography();
  syncTypographyInputs();
  try {
    localStorage.removeItem(TYPOGRAPHY_STORAGE_KEY);
  } catch {
    // Los valores predeterminados ya quedaron aplicados en esta sesión.
  }
}

function initializeTypography() {
  state.typography = restoreTypography();
  applyTypography();
  renderTypographyControls();
  persistTypography();
}

function renderClientOptions(search = "") {
  const clients = filterAndRankRetailClients(state.catalog.clients, search);

  elements.clientOptions.innerHTML = clients.length
    ? clients.map((client) => {
      const selected = String(client.id) === String(activeList().clientId);
      return `
        <button class="rd-client-option ${selected ? "is-selected" : ""}" type="button" data-retail-client="${client.id}" role="option" aria-selected="${selected}">
          <span><strong>${escapeHtml(client.name)}</strong><small>${escapeHtml(client.document || "Sin documento")}</small></span>
          <b>${selected ? "Seleccionado" : "Asignar"}</b>
        </button>
      `;
    }).join("")
    : '<p class="rd-empty-list">No hay clientes que coincidan con la búsqueda.</p>';
}

function openClientModal() {
  elements.clientSearch.value = "";
  renderClientOptions();
  openModal(elements.clientModal);
  elements.clientSearch.focus();
  openTouchKeyboard(elements.clientSearch);
}

function assignClient(clientId) {
  const client = state.catalog.clients.find((entry) => String(entry.id) === String(clientId));
  if (!client) return;

  const list = activeList();
  if (list.saving) return;
  if (String(list.clientId) !== String(client.id)) {
    list.clientId = String(client.id);
  }
  persistLists();
  closeModal(elements.clientModal);
  renderAll();
  setMessage(`${client.name} asignado a la lista ${state.activeList + 1}.`);
}

function priceChickenTypeForList(list = activeList()) {
  if (RETAIL_STATION === "2") return selectedChickenType();

  const knownCodes = [...new Set(
    list.items
      .map((item) => chickenTypeByCode(item.chickenTypeCode)?.code)
      .filter(Boolean)
  )];
  return knownCodes.length === 1
    ? chickenTypeByCode(knownCodes[0])
    : selectedChickenType();
}

function applyDirectTicketPrice(listIndex, chickenTypeCode, baseValue, rawValue) {
  const list = state.lists[listIndex];
  const chickenType = chickenTypeByCode(chickenTypeCode);
  if (!list || !chickenType) return false;

  const raw = String(rawValue ?? "").trim();
  const value = Number(raw);
  if (
    raw !== ""
    && (
      !hasAtMostMoneyDecimals(raw)
      || !Number.isFinite(value)
      || value < 0.01
      || value > 99999999.99
    )
  ) {
    showLocalActionIssue({
      caption: "Precio no aplicado",
      title: "El precio manual no es válido",
      message: `No se modificó el precio de ${chickenType.name} en la lista ${listIndex + 1}.`,
      details: [{ label: "Valor ingresado", value: raw || "Vacío" }],
      help: "El precio debe estar entre S/ 0.01 y S/ 99,999,999.99 y usar como máximo dos decimales."
    });
    return false;
  }

  const nextOverrides = { ...(list.priceOverrides || {}) };
  delete nextOverrides[chickenTypeCode];
  const normalizedValue = raw === "" ? null : roundMoney(value);
  const usesBasePrice = normalizedValue === null
    || moneyToCents(normalizedValue) === moneyToCents(baseValue);
  if (!usesBasePrice) {
    nextOverrides[chickenTypeCode] = normalizedValue;
  }

  list.priceOverrides = nextOverrides;
  persistLists();
  renderAll();
  setMessage(usesBasePrice
    ? `Se restauró el precio vigente de ${chickenType.name} en la lista ${listIndex + 1}.`
    : `Precio de ${chickenType.name} cambiado a ${formatMoney(normalizedValue)} para este ticket.`);
  return true;
}

function syncJourneyPrice(chickenTypeCode, value) {
  const normalizedValue = Number(value);
  const price = Number.isFinite(normalizedValue) && normalizedValue > 0
    ? {
        price_kg: roundMoney(normalizedValue),
        source: "GENERAL",
        history_id: null
      }
    : null;

  if (price) {
    state.catalog.general_prices[chickenTypeCode] = price;
  } else {
    delete state.catalog.general_prices[chickenTypeCode];
  }
  state.catalog.clients.forEach((client) => {
    const clientPrices = client.prices;
    if (!clientPrices || typeof clientPrices !== "object") return;

    const current = clientPrices[chickenTypeCode];
    const source = String(current?.source || "").toUpperCase();
    if (source !== "CLIENTE") {
      if (price) {
        clientPrices[chickenTypeCode] = { ...price };
      } else {
        delete clientPrices[chickenTypeCode];
      }
    }
  });

}

function syncJourneyPriceSnapshot(globalPrices) {
  if (!globalPrices || typeof globalPrices !== "object") {
    throw new Error("El servidor no devolvió los precios vigentes de la jornada.");
  }

  let changed = false;
  RETAIL_JOURNEY_PRICE_TYPE_CODES.forEach((chickenTypeCode) => {
    const currentValue = currentGeneralPrice(chickenTypeCode)?.value ?? null;
    const rawValue = Number(globalPrices[chickenTypeCode]);
    const nextValue = Number.isFinite(rawValue) && rawValue > 0
      ? roundMoney(rawValue)
      : null;
    const sameValue = currentValue === null && nextValue === null
      || (currentValue !== null
        && nextValue !== null
        && moneyToCents(currentValue) === moneyToCents(nextValue));
    if (sameValue) return;

    syncJourneyPrice(chickenTypeCode, nextValue);
    changed = true;
  });

  return changed;
}

async function refreshJourneyPrices(options = {}) {
  const force = Boolean(options.force);
  const allowWhileSaving = Boolean(options.allowWhileSaving);
  if (
    RETAIL_STATION !== "2"
    || state.loading
    || (state.savingJourneyPrice && !allowWhileSaving)
  ) return false;
  if (journeyPriceRefreshPromise) {
    if (!force) return journeyPriceRefreshPromise;
    const pendingRefresh = journeyPriceRefreshPromise;
    try {
      await pendingRefresh;
    } catch {
      // La lectura forzada siguiente será la fuente de verdad.
    }
    if (journeyPriceRefreshPromise && journeyPriceRefreshPromise !== pendingRefresh) {
      return journeyPriceRefreshPromise;
    }
  }

  const requestedRevision = journeyPriceRevision;
  const request = apiRequest(`${RETAIL_API_BASE}/precios-jornada`)
    .then((response) => {
      if (requestedRevision !== journeyPriceRevision) return false;
      const changed = syncJourneyPriceSnapshot(response.data?.global_prices);
      if (changed) {
        persistLists();
        renderAll();
      }
      return changed;
    });
  const trackedRequest = request.finally(() => {
    if (journeyPriceRefreshPromise === trackedRequest) {
      journeyPriceRefreshPromise = null;
    }
  });
  journeyPriceRefreshPromise = trackedRequest;
  return trackedRequest;
}

async function refreshRetailCatalogPrices() {
  const response = await apiRequest(`${RETAIL_API_BASE}/catalogo`);
  const data = response.data;
  if (
    !data
    || !Array.isArray(data.clients)
    || !data.general_prices
    || typeof data.general_prices !== "object"
  ) {
    throw new Error("El servidor no devolvió el catálogo vigente de precios minoristas.");
  }

  state.catalog.clients = data.clients;
  state.catalog.general_prices = { ...data.general_prices };
  persistLists();
  renderAll();
}

function listPriceSnapshot(list) {
  return Object.fromEntries(
    [...new Set(list.items.map((item) => item.chickenTypeCode))]
      .map((chickenTypeCode) => [
        chickenTypeCode,
        effectivePrice(list, chickenTypeCode)?.value ?? null
      ])
  );
}

function changedListPrices(before, after) {
  return Object.keys({ ...before, ...after }).filter((chickenTypeCode) => {
    const previous = before[chickenTypeCode] ?? null;
    const current = after[chickenTypeCode] ?? null;
    if (previous === null || current === null) return previous !== current;
    return moneyToCents(previous) !== moneyToCents(current);
  });
}

async function applyDirectJourneyPrice(
  listIndex,
  chickenTypeCode,
  rawValue,
  expectedJourneyPrice
) {
  const chickenType = chickenTypeByCode(chickenTypeCode);
  const raw = String(rawValue ?? "").trim();
  const value = Number(raw);
  if (
    !chickenType
    || raw === ""
    || !hasAtMostMoneyDecimals(raw)
    || !Number.isFinite(value)
    || value < 0.01
    || value > 99999999.99
  ) {
    showLocalActionIssue({
      caption: "Precio de jornada no aplicado",
      title: "El precio de la jornada no es válido",
      message: `No se modificó el precio de ${chickenType?.name || "la columna activa"}.`,
      details: [{ label: "Valor ingresado", value: raw || "Vacío" }],
      help: "El precio debe estar entre S/ 0.01 y S/ 99,999,999.99 y usar como máximo dos decimales."
    });
    return false;
  }

  const normalizedValue = roundMoney(value);
  const previousJourneyPrice = currentGeneralPrice(chickenTypeCode)?.value ?? null;
  journeyPriceRevision += 1;
  state.savingJourneyPrice = true;
  renderAll();
  setMessage(`Guardando ${formatMoney(normalizedValue)} como precio de la jornada de ${chickenType.name}...`);

  try {
    const response = await apiRequest("/operacion/precios-jornada", {
      method: "PUT",
      body: JSON.stringify({
        global_prices: {
          [chickenTypeCode]: formatMoneyValue(normalizedValue)
        },
        expected_prices: {
          [chickenTypeCode]: expectedJourneyPrice === null
            ? null
            : formatMoneyValue(expectedJourneyPrice)
        }
      })
    });
    const savedValue = Number(response.data?.global_prices?.[chickenTypeCode]);
    if (!Number.isFinite(savedValue) || savedValue <= 0) {
      throw new Error("El servidor guardó el precio, pero no devolvió el valor vigente.");
    }

    syncJourneyPrice(chickenTypeCode, savedValue);
    persistLists();
    setMessage(
      `Precio de la jornada de ${chickenType.name} actualizado a ${formatMoney(savedValue)} desde la columna ${listIndex + 1}.`
    );
    return true;
  } catch (error) {
    const validationMessage = Object.values(error.data?.errors || {})[0]?.[0];
    const journeyChanged = Object.keys(error.data?.errors || {})
      .some((field) => field.startsWith("expected_prices"));
    if (journeyChanged) {
      try {
        await refreshJourneyPrices({ force: true, allowWhileSaving: true });
      } catch {
        // El rechazo del servidor conserva el precio anterior en pantalla.
      }
    }
    const currentJourneyPrice = currentGeneralPrice(chickenTypeCode)?.value ?? null;
    showLocalActionIssue({
      caption: "Precio de jornada no guardado",
      title: `No se actualizó el precio de ${chickenType.name}`,
      message: validationMessage || error.message || "No se pudo guardar el nuevo precio.",
      details: [{
        label: journeyChanged ? "Precio vigente ahora" : "Precio de jornada anterior",
        value: (journeyChanged ? currentJourneyPrice : previousJourneyPrice) === null
          ? "No configurado"
          : formatMoney(journeyChanged ? currentJourneyPrice : previousJourneyPrice)
      }],
      help: "El precio anterior se conserva. Revisa la conexión e inténtalo nuevamente."
    });
    return false;
  } finally {
    state.savingJourneyPrice = false;
    renderAll();
  }
}

function openDirectPriceEditor() {
  if (isTurkeyType() && RETAIL_STATION !== "2") {
    openTicketPriceEditor();
    return;
  }

  if (!JOURNEY_PRICE_MANAGEMENT_ENABLED) {
    setMessage("La edición de precios de la jornada está desactivada en el servidor.", true);
    return;
  }

  const listIndex = state.activeList;
  const list = state.lists[listIndex];
  const chickenType = list ? priceChickenTypeForList(list) : null;
  const client = clientFor(list);

  if (
    RETAIL_STATION !== "2"
    || state.savingJourneyPrice
    || !list
    || !chickenType
    || !elements.directPriceInput
  ) {
    showLocalActionIssue({
      caption: "Precio no disponible",
      title: "No hay un producto activo en esta columna",
      message: "No se abrió el teclado porque no se pudo identificar el producto de la columna activa.",
      details: [{ label: "Lista activa", value: `Lista ${listIndex + 1}` }],
      help: "Selecciona nuevamente la columna e inténtalo otra vez."
    });
    return;
  }

  const price = effectivePrice(list, chickenType.code);
  const journeyPrice = currentGeneralPrice(chickenType.code);
  const expectedJourneyPrice = journeyPrice?.value ?? null;
  const editorPrice = price || journeyPrice;

  elements.directPriceInput.value = editorPrice ? formatMoneyValue(editorPrice.value) : "";
  elements.directPriceInput.placeholder = editorPrice ? formatMoneyValue(editorPrice.value) : "0.00";
  elements.directPriceInput.dataset.retailKeyboardLabel =
    `Precio actual de la columna de ${chickenType.name}; al aceptar se cambia la jornada`;
  elements.directPriceInput.dataset.retailPriceCode = chickenType.code;
  const source = String(price?.source || "").toUpperCase();
  const sourceDescription = source === "MANUAL"
    ? "el cambio propio de la columna"
    : source === "CLIENTE"
      ? `la tarifa propia de ${client?.name || "este cliente"}`
      : "el precio de la jornada";
  setMessage(
    `El teclado muestra ${sourceDescription}; al aceptar cambiará únicamente el precio de la jornada de ${chickenType.name}.`
  );
  openTouchKeyboard(elements.directPriceInput, {
    lockStation: true,
    acceptHandler: (value) => applyDirectJourneyPrice(
      listIndex,
      chickenType.code,
      value,
      expectedJourneyPrice
    )
  });
}

function openTicketPriceEditor() {
  const listIndex = state.activeList;
  const list = state.lists[listIndex];
  const chickenType = list ? priceChickenTypeForList(list) : null;
  const base = list && chickenType ? basePrice(list, chickenType.code) : null;

  if (state.savingJourneyPrice || !list || !chickenType || !elements.directPriceInput) {
    showLocalActionIssue({
      caption: "Precio no disponible",
      title: "No hay un producto activo en esta columna",
      message: "No se abrió el teclado porque no se pudo identificar el producto de la columna activa.",
      details: [{ label: "Lista activa", value: `Lista ${listIndex + 1}` }],
      help: "Selecciona nuevamente la columna e inténtalo otra vez."
    });
    return;
  }

  if (!base) {
    showLocalActionIssue({
      caption: "Precio no disponible",
      title: `Falta el precio base de ${chickenType.name}`,
      message: "Primero debe existir un precio de cliente o de jornada para poder cambiar el precio de esta columna.",
      details: [{ label: "Lista activa", value: `Lista ${listIndex + 1}` }],
      help: "Configura el precio base y vuelve a intentarlo."
    });
    return;
  }

  const price = effectivePrice(list, chickenType.code) || base;
  elements.directPriceInput.value = formatMoneyValue(price.value);
  elements.directPriceInput.placeholder = formatMoneyValue(base.value);
  elements.directPriceInput.dataset.retailKeyboardLabel =
    `Precio exclusivo de la columna de ${chickenType.name} para este ticket`;
  elements.directPriceInput.dataset.retailPriceCode = chickenType.code;
  setMessage(
    `Cambiar precio modifica únicamente esta columna de ${chickenType.name}; no altera la tarifa del cliente ni el precio de la jornada.`
  );
  openTouchKeyboard(elements.directPriceInput, {
    lockStation: true,
    acceptHandler: (value) => applyDirectTicketPrice(
      listIndex,
      chickenType.code,
      base.value,
      value
    )
  });
}

function requiresDelivery(list) {
  return list.operationType === OPERATION_SALE
    && Boolean(clientFor(list))
    && list.items.some((item) => Number(item.trayCount || 0) > 0);
}

function continueDispatchRegistration() {
  const list = activeList();
  const delivery = requiresDelivery(list)
    ? buildRetailDeliveryPayload(RETAIL_DELIVERY_MODE_PENDING_ASSIGNMENT)
    : null;
  void saveDispatch(delivery);
}

function setDeliveryMessage(message = "", isError = false) {
  elements.deliveryMessage.textContent = message;
  elements.deliveryMessage.classList.toggle("is-error", Boolean(isError));
}

function renderDeliveryOptions(list) {
  const trucks = state.catalog.delivery_trucks || [];
  const drivers = state.catalog.delivery_drivers || [];
  const client = clientFor(list);
  const totals = listTotals(list);

  state.deliveryMode = null;
  elements.deliverySummary.textContent = `${client?.name || "Cliente"} · ${trayQuantityLabel(totals.trays)}. Elige cómo saldrá el pedido. Las bandejas permanecerán registradas a nombre del cliente en cualquiera de las dos opciones.`;
  elements.deliveryTruck.innerHTML = `
    <option value="">Selecciona un camión</option>
    ${trucks.map((truck) => {
      const detail = truck.detail || [truck.brand, truck.model, truck.color, truck.description].filter(Boolean).join(" · ");
      return `<option value="${Number(truck.id)}">${escapeHtml(truck.plate)}${detail ? ` · ${escapeHtml(detail)}` : ""}</option>`;
    }).join("")}
  `;
  elements.deliveryDriver.innerHTML = `
    <option value="">Selecciona un chofer</option>
    ${drivers.map((driver) => {
      const document = driver.document || [driver.document_type, driver.document_number].filter(Boolean).join(" ");
      return `<option value="${Number(driver.id)}">${escapeHtml(driver.name)}${document ? ` · ${escapeHtml(document)}` : ""}</option>`;
    }).join("")}
  `;

  renderDeliveryMode();
}

function renderDeliveryMode() {
  const trucks = state.catalog.delivery_trucks || [];
  const drivers = state.catalog.delivery_drivers || [];
  const companyTruckSelected = state.deliveryMode === RETAIL_DELIVERY_MODE_COMPANY_TRUCK;
  const customerPickupSelected = state.deliveryMode === RETAIL_DELIVERY_MODE_CUSTOMER_PICKUP;
  const fleetReady = trucks.length > 0 && drivers.length > 0;
  const vehicleSelected = Number.isInteger(Number(elements.deliveryTruck.value))
    && Number(elements.deliveryTruck.value) > 0;
  const driverSelected = Number.isInteger(Number(elements.deliveryDriver.value))
    && Number(elements.deliveryDriver.value) > 0;

  elements.deliveryModeOptions.querySelectorAll("[data-retail-delivery-mode]").forEach((button) => {
    const selected = button.dataset.retailDeliveryMode === state.deliveryMode;
    button.classList.toggle("is-selected", selected);
    button.setAttribute("aria-checked", String(selected));
  });
  elements.deliveryFields.hidden = !companyTruckSelected;
  elements.deliveryTruck.disabled = !companyTruckSelected;
  elements.deliveryDriver.disabled = !companyTruckSelected;
  elements.confirmDelivery.disabled = !customerPickupSelected
    && !(companyTruckSelected && fleetReady && vehicleSelected && driverSelected);

  if (customerPickupSelected) {
    elements.deliveryTruck.value = "";
    elements.deliveryDriver.value = "";
    setDeliveryMessage("Se registrará el retiro directo. El cliente conservará el saldo de las bandejas, sin asignar camión ni chofer.");
    return;
  }

  if (companyTruckSelected) {
    setDeliveryMessage(fleetReady
      ? "Selecciona el camión y el chofer. Ambos quedarán vinculados al ticket y al movimiento de bandejas."
      : "No hay camión y chofer activos suficientes. Puedes elegir «Cliente retira directamente» o completar la flota antes de registrar.", !fleetReady);
    return;
  }

  setDeliveryMessage("Selecciona una modalidad para continuar.");
}

function selectDeliveryMode(requestedMode) {
  const mode = resolveRetailDeliveryMode(requestedMode);
  if (!mode) return;
  if (mode !== state.deliveryMode) {
    elements.deliveryTruck.value = "";
    elements.deliveryDriver.value = "";
  }
  state.deliveryMode = mode;
  renderDeliveryMode();
}

function showMissingPricesError(list, missingTypes = missingPriceTypes(list)) {
  const client = clientFor(list);
  const details = missingTypes.map((code) => {
    const type = state.catalog.chicken_types.find((item) => item.code === code);
    return {
      label: type?.name || code,
      value: client
        ? `El cliente ${client.name} no tiene un precio base vigente para este producto.`
        : "No existe un precio general base vigente para este producto."
    };
  });
  const message = client
    ? "Faltan precios base vigentes del cliente. Configúralos en Directorio antes de grabar; Cambiar precio solo personaliza una tarifa base existente para este ticket."
    : "Faltan precios generales base vigentes. Configúralos en Directorio antes de grabar; Cambiar precio solo personaliza una tarifa base existente para este ticket.";

  showRegistrationIssue(message, details, "Faltan precios para grabar");
}

function prepareDispatchRegistration() {
  const list = activeList();
  if (!list || list.saving || !list.items.length) return;
  if (!clientFor(list) && !isPublicSale(list)) {
    showLocalActionIssue({
      caption: "Cliente requerido",
      title: "Asigna un cliente al ticket",
      message: "No se registró el despacho porque la lista no tiene un cliente asignado.",
      help: "Cierra este aviso, usa Asignar cliente y luego vuelve a grabar."
    });
    return;
  }
  const missingPrices = missingPriceTypes(list);
  if (missingPrices.length) {
    showMissingPricesError(list, missingPrices);
    return;
  }

  continueDispatchRegistration();
}

function submitDelivery(event) {
  event.preventDefault();
  if (!state.deliveryMode) {
    setDeliveryMessage("Selecciona si el cliente retira directamente o si se entregará con un camión de la empresa.", true);
    return;
  }

  const delivery = buildRetailDeliveryPayload(
    state.deliveryMode,
    elements.deliveryTruck.value,
    elements.deliveryDriver.value
  );
  if (!delivery) {
    setDeliveryMessage("Selecciona el camión y el chofer responsables de llevar las bandejas.", true);
    return;
  }

  closeModal(elements.deliveryModal);
  void saveDispatch(delivery);
}

function showRegisteredTicket(ticket) {
  const operationLabel = ticket.operation_type === OPERATION_RETURN ? "Devolución" : "Venta";
  const customerLabel = ticket.client?.name || ticket.customer_label || "Cliente no disponible";
  elements.lastTicket.hidden = false;
  elements.lastTicket.innerHTML = `
    <span><strong>${escapeHtml(operationLabel)} ${escapeHtml(ticket.code)}</strong><br>${escapeHtml(customerLabel)}</span>
    <span>${trayQuantityLabel(ticket.totals?.trays)} · ${formatWeight(ticket.totals?.net_weight_kg || 0)} · <strong>${formatMoney(ticket.totals?.amount || 0)}</strong></span>
  `;
  globalThis.setTimeout(() => {
    elements.lastTicket.hidden = true;
  }, 8000);
}

function clearRegisteredList(listIndex, draftId, ticket) {
  const current = state.lists[listIndex];
  if (!current || current.draftId !== draftId) return;

  state.lists[listIndex] = emptyList();
  if (state.pendingCapture?.listIndex === listIndex) state.pendingCapture = null;
  if (state.selectedItem?.listIndex === listIndex) state.selectedItem = null;
  persistLists();
  renderAll();
  showRegisteredTicket(ticket);
  setMessage(`${ticket.code} quedó registrado. La lista ${listIndex + 1} ya está disponible para un nuevo despacho.`);
}

function printRegisteredTicket(ticket) {
  const ticketTitle = Object.prototype.hasOwnProperty.call(ticket || {}, "ticket_title")
    ? ticket.ticket_title
    : state.catalog.ticket_title;
  const ticketMessage = Object.prototype.hasOwnProperty.call(ticket || {}, "ticket_message")
    ? ticket.ticket_message
    : state.catalog.ticket_message;

  return new Promise((resolve, reject) => {
    printWeightControlTicket(buildRetailTicketPrintData(ticket, ticketMessage, ticketTitle), {
      frameTitle: `Impresión de ${ticket.code}`,
      logoView: RETAIL_STATION === "2" ? "despacho_minorista_2" : "despacho_minorista_1",
      onSuccess: resolve,
      onError: () => reject(new Error("El ticket quedó guardado, pero no se pudo abrir la ventana de impresión."))
    });
  });
}

function showPrintError(ticket, error) {
  const message = error?.message || "El ticket quedó guardado, pero no se pudo abrir la impresión.";
  state.pendingPrintTicket = ticket;
  setMessage(message, true);
  showRetailError({
    caption: "Impresión pendiente",
    title: "Ticket guardado correctamente",
    message: `${ticket.code} sí quedó registrado. No vuelvas a capturar este despacho.`,
    help: "La lista ya quedó liberada para evitar duplicados. Puedes reintentar la impresión desde esta ventana.",
    canRetryPrint: true,
    details: [
      { label: "Impresión", value: message },
      { label: "Estado del registro", value: "Ticket, pesadas y cuenta por cobrar guardados correctamente." }
    ]
  });
}

async function printTicketAndReport(ticket) {
  try {
    await printRegisteredTicket(ticket);
    state.pendingPrintTicket = null;
    setMessage(`${ticket.code} enviado a impresión.`);
    return true;
  } catch (error) {
    showPrintError(ticket, error);
    return false;
  }
}

async function retryPendingPrint() {
  const ticket = state.pendingPrintTicket;
  if (!ticket || !ownsDispatchStation()) return;

  state.pendingPrintTicket = null;
  closeModal(elements.errorModal);
  elements.station.inert = true;
  try {
    const { data } = await apiRequest(`${RETAIL_API_BASE}/tickets/${ticket.id}/impresion`, {
      method: "POST",
      body: JSON.stringify({ draft_id: ticket.draft_id })
    });
    if (!ownsDispatchStation()) return;
    if (data?.id !== ticket.id || data.draft_id !== ticket.draft_id || data.code !== ticket.code
      || data.status !== "CERRADO" || data.channel !== "MINORISTA"
      || !Array.isArray(data.weighings) || !data.weighings.length) {
      throw new Error("No se pudo verificar la copia del ticket.");
    }
    await printTicketAndReport(data);
  } catch (error) {
    showPrintError(ticket, new Error(error.data?.errors?.ticket?.[0] || "No se pudo verificar el ticket para reimprimirlo."));
  } finally {
    if (!hasOpenRetailModal()) elements.station.inert = false;
  }
}

async function saveDispatch(delivery = null) {
  if (!ownsDispatchStation()) return;
  const listIndex = state.activeList;
  const list = state.lists[listIndex];
  if (!list || list.saving || !list.items.length) return;
  const pricesBeforeRefresh = RETAIL_STATION === "2" ? listPriceSnapshot(list) : null;

  if (RETAIL_STATION !== "2") {
    const missingPrices = missingPriceTypes(list);
    if (missingPrices.length) {
      showMissingPricesError(list, missingPrices);
      return;
    }
  }

  list.saving = true;
  elements.station.inert = true;
  renderLists();
  setMessage(RETAIL_STATION === "2"
    ? `Verificando los precios vigentes antes de grabar la lista ${listIndex + 1}...`
    : `Grabando ${list.operationType === OPERATION_RETURN ? "devolución" : "venta"} de la lista ${listIndex + 1}...`);

  try {
    let expectedPrices = {};
    if (RETAIL_STATION === "2") {
      try {
        await refreshJourneyPrices({ force: true });
      } catch (error) {
        const presentation = getRetailDispatchErrorPresentation(error);
        setMessage("No se pudieron verificar los precios vigentes de la jornada.", true);
        showRetailError({
          ...presentation,
          caption: "Precios no verificados",
          title: "No se grabó el ticket",
          message: "No fue posible confirmar el precio vigente antes de registrar el despacho.",
          help: "Revisa la conexión y vuelve a presionar Grabar. La lista permanece intacta."
        });
        return;
      }

      const pricesAfterRefresh = listPriceSnapshot(list);
      const changedPriceCodes = changedListPrices(pricesBeforeRefresh, pricesAfterRefresh);
      if (changedPriceCodes.length) {
        showLocalActionIssue({
          caption: "Precio de jornada actualizado",
          title: "Revisa el nuevo total antes de grabar",
          message: "Otra estación cambió un precio de la jornada y esta lista fue recalculada.",
          details: changedPriceCodes.map((chickenTypeCode) => ({
            label: chickenTypeByCode(chickenTypeCode)?.name || chickenTypeCode,
            value: `${pricesBeforeRefresh[chickenTypeCode] === null
              ? "Sin precio"
              : formatMoney(pricesBeforeRefresh[chickenTypeCode])} → ${pricesAfterRefresh[chickenTypeCode] === null
              ? "Sin precio"
              : formatMoney(pricesAfterRefresh[chickenTypeCode])}`
          })),
          help: "Cierra este aviso, revisa el precio y el total actualizados, y vuelve a presionar Grabar."
        });
        return;
      }

      const missingPrices = missingPriceTypes(list);
      if (missingPrices.length) {
        showMissingPricesError(list, missingPrices);
        return;
      }

      expectedPrices = Object.fromEntries(
        Object.entries(pricesAfterRefresh)
          .map(([chickenTypeCode, price]) => [chickenTypeCode, formatMoneyValue(price)])
      );

      setMessage(`Grabando ${list.operationType === OPERATION_RETURN ? "devolución" : "venta"} de la lista ${listIndex + 1}...`);
    }

    const priceOverrides = Object.fromEntries(
      Object.entries(list.priceOverrides || {})
        .filter(([, value]) => Number.isFinite(Number(value)) && roundMoney(value) >= 0.01)
        .map(([code, value]) => [code, formatMoneyValue(value)])
    );
    if (!ownsDispatchStation() || state.lists[listIndex] !== list) return;
    let response;
    try {
      response = await apiRequest(`${RETAIL_API_BASE}/tickets`, {
        method: "POST",
        body: JSON.stringify({
          draft_id: list.draftId,
          capture_ids: list.items.map((item) => item.id),
          print_requested: true,
          operation_type: list.operationType,
          client_id: list.clientId ? Number(list.clientId) : null,
          delivery,
          price_overrides: priceOverrides,
          ...(RETAIL_STATION === "2" ? { expected_prices: expectedPrices } : {}),
          weighings: list.items.map((item, index) => ({
            local_id: index + 1,
            chicken_type_code: item.chickenTypeCode,
            adjustment_code: item.adjustmentCode,
            tray_type_code: item.trayTypeCode,
            weight_source: item.weightSource,
            birds_per_tray: item.birdsPerTray,
            tray_count: item.trayCount,
            read_weight_kg: item.readWeight,
            expected_tare_kg: item.tareWeight,
            expected_net_kg: item.netWeight,
            weighed_at: item.weighedAt,
            scale_reading: item.weightSource === "MANUAL" ? null : (item.scaleReading || null)
          }))
        })
      });
    } catch (error) {
      if (!ownsDispatchStation() || state.lists[listIndex] !== list) return;
      const conflict = error.data?.errors?.draft_id?.[0] || error.data?.errors?.capture_ids?.[0];
      if (error.status === 422 && conflict) {
        showLocalActionIssue({
          caption: "Registro detenido",
          title: "Revisa las pesadas del ticket",
          message: conflict,
          help: "La lista se conserva. Verifica el registro en Gestión de pesadas antes de continuar."
        });
        return;
      }
      const priceChanged = RETAIL_STATION === "2"
        && Object.keys(error.data?.errors || {})
          .some((field) => field.startsWith("expected_prices"));
      if (priceChanged) {
        try {
          await refreshRetailCatalogPrices();
        } catch {
          // El servidor ya rechazó el ticket; la lista permanece intacta.
        }
        showLocalActionIssue({
          caption: "Precio actualizado durante la grabación",
          title: "No se guardó el ticket",
          message: Object.values(error.data?.errors || {})[0]?.[0]
            || "El precio cambió antes de terminar el registro.",
          help: "Revisa el precio y el total vigentes, y vuelve a presionar Grabar."
        });
        return;
      }

      const presentation = getRetailDispatchErrorPresentation(error);
      setMessage(presentation.summary, true);
      showRetailError(presentation);
      return;
    }

    const ticket = response?.data;
    if (!ownsDispatchStation() || state.lists[listIndex] !== list) return;
    if (!matchesRetailTicket(ticket, list, response)) {
      showLocalActionIssue({
        caption: "Impresión detenida",
        title: "No se pudo verificar el registro",
        message: "Se conservaron todas las pesadas. No vuelvas a capturar esta operación.",
        details: [
          { label: "Ticket recibido", value: ticket?.code || "Sin código" },
          { label: "Pesadas en la lista", value: String(list.items.length) },
          { label: "Pesadas recibidas", value: String(ticket?.weighings?.length ?? 0) }
        ],
        help: "Revisa el ticket en Gestión de pesadas. Puedes volver a grabar la misma lista sin modificarla."
      });
      return;
    }
    state.deliveryMode = null;
    if (response.already_registered === true) {
      clearRegisteredList(listIndex, list.draftId, ticket);
      state.pendingPrintTicket = ticket;
      const message = `El ticket ${ticket.code} ya existe con estas pesadas. No se creó otro ticket.`;
      setMessage(message);
      showRetailError({
        caption: "Registro verificado",
        title: "Ticket ya registrado",
        message,
        help: "La lista quedó disponible. Si necesitas una copia, pulsa Reintentar impresión.",
        canRetryPrint: true
      });
      return;
    }
    setMessage(`${response.message || "Despacho minorista registrado correctamente."} Abriendo impresión; también puedes elegir Guardar como PDF.`);
    clearRegisteredList(listIndex, list.draftId, ticket);
    await printTicketAndReport(ticket);
  } finally {
    if (state.lists[listIndex] === list) list.saving = false;
    renderLists();
    if (!hasOpenRetailModal()) {
      elements.station.inert = false;
      elements.station.removeAttribute("aria-hidden");
    }
  }
}

function serialOptionsFromForm() {
  return {
    baudRate: Number(elements.baudRate.value),
    dataBits: Number(elements.dataBits.value),
    stopBits: Number(elements.stopBits.value),
    parity: elements.parity.value,
    flowControl: elements.flowControl.value
  };
}

function applySerialOptionsToForm(options = {}) {
  const serial = { ...RETAIL_SCALE_SERIAL_DEFAULTS, ...(options || {}) };
  elements.baudRate.value = serial.baudRate;
  elements.dataBits.value = String(serial.dataBits);
  elements.stopBits.value = String(serial.stopBits);
  elements.parity.value = serial.parity;
  elements.flowControl.value = serial.flowControl;
}

function renderScaleStatus(payload = state.scaleState) {
  const scaleState = payload?.state || payload || state.scale?.getState?.() || {};
  state.scaleState = scaleState;
  const status = scaleState.status || "offline";
  const statusText = scaleState.statusMessage || "Balanza sin conexión";
  const className = status === "connected"
    ? "is-connected"
    : status === "connecting"
      ? "is-connecting"
      : status === "error"
        ? "is-error"
        : "is-offline";

  [elements.scaleTopStatus, elements.settingsStatus].forEach((element) => {
    element.className = `rd-status-chip ${className}`;
    element.querySelector("span").textContent = statusText;
    element.title = statusText;
  });

  const capabilities = scaleState.capabilities || {};
  elements.connectBle.disabled = status === "connecting" || status === "connected" || !capabilities.bluetooth;
  elements.connectSerial.disabled = status === "connecting" || status === "connected" || !capabilities.serial;
  elements.disconnectScale.disabled = status !== "connecting" && status !== "connected" && !scaleState.autoConnectMode;
}

function renderSettingsAdjustments() {
  const chickenAdjustments = state.catalog.adjustments
    .filter((adjustment) => adjustment.code !== RETAIL_TURKEY_CODE);
  elements.defaultAdjustment.innerHTML = chickenAdjustments.map((adjustment) => `
    <option value="${escapeHtml(adjustment.code)}" ${adjustment.is_default ? "selected" : ""}>${escapeHtml(adjustment.name)}</option>
  `).join("");

  elements.settingsAdjustments.innerHTML = state.catalog.adjustments.map((adjustment) => `
    <article class="rd-adjustment-setting">
      <strong>${escapeHtml(adjustment.name)}</strong>
      <small>${adjustment.code === RETAIL_TURKEY_CODE
        ? "Merma independiente"
        : `${escapeHtml(adjustment.sex)} · ${escapeHtml(adjustment.presentation)}`}</small>
      <label>
        <span>${adjustment.code === RETAIL_TURKEY_CODE ? "Gramos/pavo" : "Gramos/pollo"}</span>
        <input type="number" min="0" max="100000" step="1" value="${Number(adjustment.additional_grams || 0)}" data-retail-setting-adjustment="${escapeHtml(adjustment.code)}" inputmode="none" readonly data-retail-keyboard="integer" data-retail-keyboard-label="${adjustment.code === RETAIL_TURKEY_CODE ? "Merma en gramos por pavo" : `Gramos adicionales para ${escapeHtml(adjustment.name)}`}" >
      </label>
    </article>
  `).join("");
}

function fillSettingsForm() {
  const serialOptions = state.scale?.getState?.().serialOptions || RETAIL_SCALE_SERIAL_DEFAULTS;
  applySerialOptionsToForm(serialOptions);
  elements.settingsScaleName.textContent = state.catalog.scale?.name || "Balanza minorista";
  renderSettingsAdjustments();
  renderScaleStatus();
  setSettingsMessage("");
}

function applySettingsResponse(data) {
  const payload = data?.catalog || data || {};
  if (Array.isArray(payload.adjustments)) {
    state.catalog.adjustments = payload.adjustments;
  }
  if (payload.scale) {
    state.catalog.scale = payload.scale;
  }
  const defaultAdjustment = state.catalog.adjustments.find((entry) => entry.is_default);
  if (defaultAdjustment) {
    state.sex = defaultAdjustment.sex;
    state.adjustmentCode = defaultAdjustment.code;
  }
  recalculateDraftItems();
}

async function saveSettings(event) {
  event.preventDefault();
  const adjustments = [];
  let invalid = false;

  elements.settingsAdjustments.querySelectorAll("[data-retail-setting-adjustment]").forEach((input) => {
    const grams = Number(input.value);
    if (!Number.isInteger(grams) || grams < 0) invalid = true;
    adjustments.push({
      code: input.dataset.retailSettingAdjustment,
      additional_grams: grams
    });
  });

  if (invalid) {
    setSettingsMessage("Las mermas y los ajustes deben expresarse en gramos enteros mayores o iguales que cero.", true);
    return;
  }

  try {
    state.scale.configureSerial(serialOptionsFromForm());
  } catch (error) {
    setSettingsMessage(error.message, true);
    return;
  }

  elements.saveSettings.disabled = true;
  setSettingsMessage("Guardando configuración minorista...");
  try {
    const response = await apiRequest(`${RETAIL_API_BASE}/configuracion`, {
      method: "PUT",
      body: JSON.stringify({
        default_adjustment_code: elements.defaultAdjustment.value,
        adjustments
      })
    });
    applySettingsResponse(response.data);
    fillSettingsForm();
    renderAll();
    setSettingsMessage(response.message || "Configuración guardada correctamente.");
    setMessage("Configuración de balanza y merma actualizada.");
  } catch (error) {
    const validation = error.data?.errors ? Object.values(error.data.errors).flat()[0] : null;
    setSettingsMessage(validation || error.message, true);
  } finally {
    elements.saveSettings.disabled = false;
  }
}

async function connectBle() {
  scaleRestoreSuppressed = false;
  setSettingsMessage("Selecciona la balanza Bluetooth en el navegador...");
  const connected = await state.scale.connectBle();
  setSettingsMessage(connected ? "Balanza BLE conectada." : state.scale.getState().statusMessage, !connected);
}

async function connectSerial() {
  let serialOptions;
  try {
    serialOptions = state.scale.configureSerial(serialOptionsFromForm());
  } catch (error) {
    setSettingsMessage(error.message, true);
    return;
  }

  scaleRestoreSuppressed = false;
  setSettingsMessage("Selecciona el puerto serial de la balanza...");
  const connected = await state.scale.connectSerial({ serialOptions });
  setSettingsMessage(connected ? "Balanza serial conectada." : state.scale.getState().statusMessage, !connected);
}

async function disconnectScale() {
  scaleRestoreSuppressed = true;
  await state.scale.disconnect({ forget: false });
  setSettingsMessage("Balanza desconectada. La autorización quedó recordada.");
}

function applyManualScaleReading() {
  try {
    const scaleState = state.scale.setManualReading(elements.manualScaleInput.value);
    setSettingsMessage(`Lectura manual aplicada: ${formatWeight(scaleState.currentWeightKg)}.`);
  } catch (error) {
    setSettingsMessage(error.message, true);
  }
}

function openManualWeightModal() {
  elements.manualWeightEntry.value = state.liveWeight > 0 ? state.liveWeight.toFixed(3) : "";
  openTouchKeyboard(elements.manualWeightEntry, {
    lockStation: true,
    acceptHandler: applyMainManualWeight
  });
}

function applyMainManualWeight(value) {
  try {
    state.scale.setManualReading(value);
    captureWeight({ addImmediately: true });
    return true;
  } catch (error) {
    showLocalActionIssue({
      caption: "Peso manual rechazado",
      title: "El peso manual no es válido",
      message: "No se aplicó el peso ingresado y la lectura anterior se conserva.",
      details: [
        { label: "Motivo", value: error?.message || "El valor no pudo interpretarse como un peso." },
        {
          label: "Valor ingresado",
          value: String(elements.manualWeightEntry.value || "").trim() || "Campo vacío"
        }
      ],
      help: "Cierra este aviso, ingresa un peso mayor que cero con hasta tres decimales y vuelve a presionar Aceptar."
    });
    return false;
  }
}

function normalizeCatalog(data) {
  const adjustments = Array.isArray(data.adjustments) ? data.adjustments : [];
  return {
    branch: data.branch || null,
    ticket_title: String(data.ticket_title || "").trim(),
    ticket_message: String(data.ticket_message || "").trim(),
    clients: Array.isArray(data.clients) ? data.clients : [],
    general_prices: data.general_prices && typeof data.general_prices === "object"
      ? { ...data.general_prices }
      : {},
    chicken_types: (Array.isArray(data.chicken_types) ? data.chicken_types : [])
      .filter((type) => RETAIL_PRODUCT_TYPE_CODES.has(String(type?.code || "").toUpperCase())),
    tray_types: Array.isArray(data.tray_types) ? data.tray_types : [],
    delivery_trucks: Array.isArray(data.delivery_trucks) ? data.delivery_trucks : [],
    delivery_drivers: Array.isArray(data.delivery_drivers) ? data.delivery_drivers : [],
    adjustments: adjustments.map((adjustment) => ({
      ...adjustment,
      sex: String(adjustment.sex || SEX_MALE).toUpperCase(),
      presentation: String(adjustment.presentation || "CERRADO").toUpperCase(),
      additional_grams: Number(adjustment.additional_grams || 0),
      is_default: Boolean(adjustment.is_default)
    })),
    scale: data.scale || null
  };
}

function renderTrayOptions() {
  elements.trayType.innerHTML = state.catalog.tray_types.map((tray) => `
    <option value="${escapeHtml(tray.code)}">${escapeHtml(tray.name)} · tara ${Number(tray.weight_kg || 0).toFixed(3)} kg</option>
  `).join("");
  setBirdCapacityFromSelectedTray();
}

async function loadCatalog() {
  state.loading = true;
  renderLists();
  let response;
  try {
    response = await apiRequest(`${RETAIL_API_BASE}/catalogo`);
  } catch (error) {
    state.loading = false;
    renderAll();
    const presentation = getRetailDispatchErrorPresentation(error);
    setMessage(presentation.summary, true);
    showRetailError({
      ...presentation,
      caption: presentation.caption || "Error de carga",
      title: "No se pudo preparar la estación",
      message: "El servidor no entregó los datos necesarios para registrar despachos.",
      help: presentation.action === "login"
        ? "La lista guardada en este navegador se conservará mientras vuelves a iniciar sesión."
        : "Vuelve a intentarlo. Si el problema continúa, comunica el motivo mostrado al administrador."
    });
    return;
  }

  try {
    state.catalog = normalizeCatalog(response.data || {});
    const branchId = state.catalog.branch?.id || "default";
    restoreLists(branchId);
    recalculateDraftItems();
    elements.branchName.textContent = state.catalog.branch?.name || "Sucursal sin nombre";
    renderTrayOptions();
    if (isTurkeyType()) {
      syncTraySelectionForProductChange(null, RETAIL_TURKEY_CODE);
    }

    const defaultAdjustment = state.catalog.adjustments.find((adjustment) => adjustment.is_default)
      || state.catalog.adjustments[0];
    if (defaultAdjustment) {
      state.sex = defaultAdjustment.sex;
      state.adjustmentCode = defaultAdjustment.code;
    }
    ensureDressedChickenTypeSelection();

    const scaleStorageKey = buildRetailScaleStorageKey(RETAIL_STATION, branchId);
    if (RETAIL_STATION === "1") {
      migrateLegacyRetailScaleStorage({
        station: RETAIL_STATION,
        storage: globalThis.localStorage,
        targetKey: scaleStorageKey
      });
    }
    state.scale.setStorageKey(scaleStorageKey, {
      reload: true,
      persistCurrent: false
    });
    scaleRestoreReady = true;

    fillSettingsForm();
    state.loading = false;
    renderAll();
    setMessage("Estación minorista lista. Todos los despachos quedarán a crédito; los cobros se registran desde Finanzas.");
    void restoreRememberedScale("carga inicial");
  } catch (error) {
    state.loading = false;
    renderAll();
    const message = "Los datos llegaron, pero la estación no pudo inicializarse correctamente.";
    setMessage(message, true);
    showRetailError({
      caption: "Error de inicialización",
      title: "No se pudo preparar la estación",
      message,
      help: "Recarga la página. Si el problema continúa, comunica este mensaje al administrador.",
      details: [{ label: "Interfaz", value: "No se modificó ni se registró ningún despacho." }]
    });
  }
}

function updateClock() {
  elements.clock.textContent = new Intl.DateTimeFormat("es-PE", {
    hour: "2-digit",
    minute: "2-digit",
    second: "2-digit",
    hour12: false
  }).format(new Date());
}

function syncLiveScaleState(scaleState = {}) {
  state.scaleState = scaleState;
  state.liveWeight = Number.isFinite(scaleState.currentWeightKg)
    ? Number(scaleState.currentWeightKg)
    : null;
  state.liveSource = scaleState.readingSource || null;
  state.liveReadingAt = scaleState.readingAt || null;
  state.liveReadingId = scaleState.readingId || null;
  state.liveReadingStatus = scaleState.inputStatus || "unknown";
  state.liveIsStable = Boolean(scaleState.isStable);
  state.liveIsFresh = Boolean(scaleState.isFresh);
  elements.rawWeightInput.value = Number.isFinite(state.liveWeight)
    ? state.liveWeight.toFixed(3)
    : "";
}

state.scale = new RetailScaleController({
  onReading({ state: scaleState }) {
    syncLiveScaleState(scaleState);
    renderWeightPreview();
  },
  onStatus(payload) {
    syncLiveScaleState(payload.state);
    renderScaleStatus(payload);
    renderWeightPreview();
  },
  onRaw({ raw }) {
    state.liveRaw = raw || "";
    elements.scaleRaw.textContent = `Trama: ${raw || "--"}`;
    elements.scaleRaw.title = raw || "";
  }
});

elements.trayCount.addEventListener("input", renderWeightPreview);
elements.birdsPerTray.addEventListener("input", renderWeightPreview);
elements.openCustomerDisplay?.addEventListener("click", openRetailCustomerDisplay);
elements.trayType.addEventListener("change", () => {
  setBirdCapacityFromSelectedTray();
  renderWeightPreview();
});
elements.trayCountTrigger.addEventListener("click", () => openModal(elements.trayCountModal));
elements.birdsPerTrayTrigger.addEventListener("click", () => openModal(elements.birdsPerTrayModal));
elements.manualWeightTrigger.addEventListener("click", openManualWeightModal);
elements.openManualWeight.addEventListener("click", openManualWeightModal);
elements.captureWeight.addEventListener("click", captureWeight);
elements.assignClient.addEventListener("click", openClientModal);
elements.removeWeighing.addEventListener("click", openRemoveWeighingModal);
elements.confirmRemoveWeighing.addEventListener("click", confirmRemoveSelectedWeighing);
elements.assignPrice.addEventListener("click", openTicketPriceEditor);
elements.priceCard?.addEventListener("click", openDirectPriceEditor);
elements.saveDispatch.addEventListener("click", prepareDispatchRegistration);
elements.clientSearch.addEventListener("input", () => renderClientOptions(elements.clientSearch.value));
elements.deliveryModeOptions.addEventListener("click", (event) => {
  const option = event.target.closest("[data-retail-delivery-mode]");
  if (option) selectDeliveryMode(option.dataset.retailDeliveryMode);
});
elements.deliveryTruck.addEventListener("change", renderDeliveryMode);
elements.deliveryDriver.addEventListener("change", renderDeliveryMode);
elements.deliveryForm.addEventListener("submit", submitDelivery);
elements.retryPrint.addEventListener("click", () => void retryPendingPrint());
elements.openSettings.addEventListener("click", () => {
  fillSettingsForm();
  openModal(elements.settingsModal);
});
elements.openTypography?.addEventListener("click", openTypographyDrawer);
elements.typographyClose?.addEventListener("click", closeTypographyDrawer);
elements.typographyReset?.addEventListener("click", resetTypography);
elements.typographyControls?.addEventListener("click", (event) => {
  const stepButton = event.target.closest("button[data-typography-step]");
  if (stepButton) stepTypography(stepButton);
});
elements.typographyControls?.addEventListener("input", (event) => {
  if (event.target.matches("input[data-typography-variable]")) {
    updateTypographyFromInput(event.target);
  }
});
elements.typographyControls?.addEventListener("change", (event) => {
  if (event.target.matches("input[data-typography-variable]")) {
    updateTypographyFromInput(event.target, true);
  }
});
elements.settingsForm.addEventListener("submit", saveSettings);
elements.connectBle.addEventListener("click", connectBle);
elements.connectSerial.addEventListener("click", connectSerial);
elements.disconnectScale.addEventListener("click", disconnectScale);
elements.applyManualScale.addEventListener("click", applyManualScaleReading);

document.addEventListener("focusin", (event) => {
  if (event.target.matches("[data-retail-keyboard]")) {
    openTouchKeyboard(event.target);
  }
});

document.addEventListener("click", (event) => {
  const keyboardKey = event.target.closest("[data-retail-keyboard-key]");
  if (keyboardKey) {
    appendTouchKeyboardKey(keyboardKey.dataset.retailKeyboardKey);
    return;
  }

  const keyboardAction = event.target.closest("[data-retail-keyboard-action]");
  if (keyboardAction) {
    handleTouchKeyboardAction(keyboardAction.dataset.retailKeyboardAction);
    return;
  }

  const keyboardInput = event.target.closest("[data-retail-keyboard]");
  if (keyboardInput) {
    openTouchKeyboard(keyboardInput);
    return;
  }

  const closeTypographyButton = event.target.closest("[data-retail-close-typography]");
  if (closeTypographyButton) {
    closeTypographyDrawer();
    return;
  }

  const trayOption = event.target.closest("[data-retail-tray-option]");
  if (trayOption) {
    elements.trayCount.value = trayOption.dataset.retailTrayOption;
    closeModal(elements.trayCountModal);
    renderWeightPreview();
    return;
  }

  const quickTrayOption = event.target.closest("[data-retail-quick-tray-option]");
  if (quickTrayOption) {
    elements.trayCount.value = quickTrayOption.dataset.retailQuickTrayOption;
    renderWeightPreview();
    return;
  }

  const birdsOption = event.target.closest("[data-retail-birds-per-tray-option]");
  if (birdsOption) {
    elements.birdsPerTray.value = birdsOption.dataset.retailBirdsPerTrayOption;
    closeModal(elements.birdsPerTrayModal);
    renderWeightPreview();
    return;
  }

  const processedButton = event.target.closest("[data-retail-processed]");
  if (processedButton) {
    const station2ListIndex = Number(processedButton.dataset.retailListProcessed);
    if (
      RETAIL_STATION === "2"
      && Number.isInteger(station2ListIndex)
      && station2ListIndex >= 0
    ) {
      selectList(station2ListIndex);
      return;
    }
    selectChickenType(processedButton.dataset.retailProcessed);
    const defaultAdjustment = state.catalog.adjustments.find((adjustment) => adjustment.is_default)
      || state.catalog.adjustments.find((adjustment) => adjustment.code !== RETAIL_TURKEY_CODE);
    state.adjustmentCode = defaultAdjustment?.code || "";
    state.sex = defaultAdjustment?.sex || SEX_MALE;
    renderAdjustments();
    renderWeightPreview();
    renderLists();
    setMessage("Pollo beneficiado activo: no se aplicará merma.");
    return;
  }

  const turkeyButton = event.target.closest("[data-retail-turkey]");
  if (turkeyButton) {
    const station2ListIndex = Number(turkeyButton.dataset.retailListTurkey);
    if (
      RETAIL_STATION === "2"
      && Number.isInteger(station2ListIndex)
      && station2ListIndex >= 0
    ) {
      selectList(station2ListIndex);
      return;
    }

    selectChickenType(turkeyButton.dataset.retailTurkey);
    state.adjustmentCode = RETAIL_TURKEY_CODE;
    state.sex = RETAIL_TURKEY_CODE;
    renderAdjustments();
    renderWeightPreview();
    renderLists();
    setMessage("Pavo activo; se aplicará su merma independiente configurada.");
    return;
  }

  const adjustmentButton = event.target.closest("[data-retail-adjustment]");
  if (adjustmentButton) {
    ensureDressedChickenTypeSelection();
    const station2ListIndex = Number(adjustmentButton.dataset.retailListAdjustment);
    if (
      RETAIL_STATION === "2"
      && Number.isInteger(station2ListIndex)
      && station2ListIndex >= 0
    ) {
      selectList(station2ListIndex);
      return;
    }
    state.adjustmentCode = adjustmentButton.dataset.retailAdjustment;
    state.sex = selectedAdjustment()?.sex || SEX_MALE;
    renderAdjustments();
    renderWeightPreview();
    setMessage(`Pollo pelado · ${selectedAdjustment()?.name || "presentación"} activa; se aplicará la merma configurada.`);
    return;
  }

  const addButton = event.target.closest("[data-retail-add-list]");
  if (addButton) {
    selectList(addButton.dataset.retailAddList);
    return;
  }

  const itemRow = event.target.closest("[data-retail-item]");
  if (itemRow) {
    if (state.lists.some((list) => list.saving)) return;
    const separator = itemRow.dataset.retailItem.indexOf(":");
    const listIndex = Number(itemRow.dataset.retailItem.slice(0, separator));
    const itemId = itemRow.dataset.retailItem.slice(separator + 1);
    selectList(listIndex);
    if (state.activeList !== listIndex) return;
    state.selectedItem = { listIndex, id: itemId };
    renderLists();
    return;
  }

  const listCard = event.target.closest("[data-retail-list]");
  if (listCard) {
    selectList(listCard.dataset.retailList);
    return;
  }

  const operationButton = event.target.closest("[data-retail-operation]");
  if (operationButton) {
    if (activeList().saving) return;
    activeList().operationType = operationButton.dataset.retailOperation === OPERATION_RETURN
      ? OPERATION_RETURN
      : OPERATION_SALE;
    persistLists();
    renderAll();
    setMessage(`Lista ${state.activeList + 1} configurada como ${activeList().operationType === OPERATION_RETURN ? "devolución" : "venta"}.`);
    return;
  }

  const clientButton = event.target.closest("[data-retail-client]");
  if (clientButton) {
    assignClient(clientButton.dataset.retailClient);
    return;
  }

  const closeButton = event.target.closest("[data-retail-close-modal]");
  if (closeButton) {
    closeModal(document.getElementById(closeButton.dataset.retailCloseModal));
    return;
  }

  const modalBackdrop = event.target.closest(".rd-modal");
  if (modalBackdrop && event.target === modalBackdrop) closeModal(modalBackdrop);
});

document.addEventListener("keydown", (event) => {
  if (event.key === "Escape") {
    if (elements.touchKeyboard && !elements.touchKeyboard.hidden) {
      if (touchKeyboardState.accepting) {
        event.preventDefault();
        return;
      }
      closeTouchKeyboard(false);
      return;
    }
    closeTypographyDrawer();
    retailModals()
      .filter((modal) => !modal.hidden)
      .forEach(closeModal);
  }

  if (event.key === "Tab") {
    if (elements.touchKeyboard && !elements.touchKeyboard.hidden) {
      trapTabWithin(elements.touchKeyboard, event);
      return;
    }

    const openModalElement = retailModals().find((modal) => !modal.hidden);
    if (openModalElement) trapTabWithin(openModalElement, event);
  }

  if ((event.key === "Enter" || event.key === " ") && event.target.matches("[data-retail-item]")) {
    event.preventDefault();
    event.target.click();
  }

  if ((event.key === "Enter" || event.key === " ") && event.target.matches("[data-retail-list]")) {
    event.preventDefault();
    selectList(event.target.dataset.retailList);
  }
});

let clockIntervalId = null;
let journeyPriceRefreshIntervalId = null;
let scaleRestoreReady = false;
let scaleRestorePromise = null;
let scaleRestoreSuppressed = false;
let teardownStarted = false;

function restoreRememberedScale(reason = "reactivación") {
  if (!scaleRestoreReady
    || scaleRestoreSuppressed
    || teardownStarted
    || document.visibilityState === "hidden") {
    return Promise.resolve(false);
  }

  const currentState = state.scale?.getState?.() || {};
  if (!currentState.autoConnectMode) {
    return Promise.resolve(false);
  }
  if (scaleRestorePromise) {
    return scaleRestorePromise;
  }

  const restorePromise = state.scale.restoreAuthorizedConnection()
    .catch((error) => {
      if (!teardownStarted) {
        setMessage(`No se pudo restaurar la balanza durante ${reason}: ${error.message}`, true);
      }
      return false;
    });
  const trackedRestorePromise = restorePromise.finally(() => {
    if (scaleRestorePromise === trackedRestorePromise) {
      scaleRestorePromise = null;
    }
  });
  scaleRestorePromise = trackedRestorePromise;
  return trackedRestorePromise;
}

function refreshJourneyPricesInBackground() {
  if (RETAIL_STATION !== "2" || state.lists.some((list) => list.saving)) return;
  void refreshJourneyPrices()
    .then((changed) => {
      if (changed) setMessage("Los precios de la jornada se sincronizaron con la última actualización.");
    })
    .catch(() => {
      // La verificación obligatoria se repetirá antes de grabar el ticket.
    });
}

function handleRetailPageShow(event) {
  // El controlador se destruye siempre al salir para liberar GATT/Serial. Si
  // el navegador conservó el documento en BFCache, se recarga una vez para
  // crear un controlador limpio y restaurar la preferencia de esta vista.
  if (event?.persisted && teardownStarted) {
    globalThis.location.reload();
    return;
  }
  void restoreRememberedScale("el regreso a la vista");
  refreshJourneyPricesInBackground();
}

function handleRetailWindowFocus() {
  void restoreRememberedScale("la reactivación de la ventana");
  refreshJourneyPricesInBackground();
}

function handleRetailVisibilityChange() {
  if (document.visibilityState === "hidden") {
    persistLists();
    return;
  }
  void restoreRememberedScale("la reactivación de la pestaña");
  refreshJourneyPricesInBackground();
}

function teardownRetailStation(event) {
  persistLists();
  state.pendingCapture = null;
  if (teardownStarted) return;
  teardownStarted = true;
  scaleRestoreReady = false;
  if (clockIntervalId) globalThis.clearInterval(clockIntervalId);
  if (journeyPriceRefreshIntervalId) {
    globalThis.clearInterval(journeyPriceRefreshIntervalId);
    journeyPriceRefreshIntervalId = null;
  }
  if (retailCustomerDisplayHeartbeatTimer) {
    globalThis.clearInterval(retailCustomerDisplayHeartbeatTimer);
    retailCustomerDisplayHeartbeatTimer = null;
  }
  resetRetailCustomerDisplay();
  if (retailCustomerDisplayStorageTimer) {
    globalThis.clearTimeout(retailCustomerDisplayStorageTimer);
    retailCustomerDisplayStorageTimer = null;
  }
  retailCustomerDisplayChannel?.close();
  void state.scale.destroy();
}

globalThis.addEventListener("pagehide", teardownRetailStation);
globalThis.addEventListener("pageshow", handleRetailPageShow);
globalThis.addEventListener("focus", handleRetailWindowFocus);
document.addEventListener("visibilitychange", handleRetailVisibilityChange);

initializeTypography();
updateClock();
clockIntervalId = globalThis.setInterval(updateClock, 1000);
if (RETAIL_STATION === "2") {
  journeyPriceRefreshIntervalId = globalThis.setInterval(
    refreshJourneyPricesInBackground,
    JOURNEY_PRICE_REFRESH_INTERVAL_MS
  );
}
initializeRetailCustomerDisplaySync();
renderAll();
retailCustomerDisplayHeartbeatTimer = globalThis.setInterval(
  () => publishRetailCustomerDisplayState(),
  2000
);
renderScaleStatus(state.scale.getState());
loadCatalog();

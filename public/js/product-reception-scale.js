import {
  RetailScaleController, RETAIL_SCALE_BLE_PROFILES, normalizeRetailSerialOptions, parseRetailScalePayload
} from "./despacho-minorista-balanza.js?v=20261217-1";
import { productDispatchStation } from "./despacho-productos-despacho-utils.js?v=20261207-3";

const defaults = {
  unit: "kg", decimals: "0", order: "normal", transmission: "continuous",
  encoding: "auto", framing: "auto", width: "8", service: "", characteristic: ""
};

function bluetoothUuid(input) {
  const id = String(input || "").trim().toLowerCase().replace(/^0x/, "");
  if (!id) return "";
  if (/^(?:[\da-f]{4}|[\da-f]{8})$/.test(id)) return id.padStart(8, "0") + "-0000-1000-8000-00805f9b34fb";
  if (/^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/.test(id)) return id;
  throw new Error("Revisa los UUID de Bluetooth. Usa 4 u 8 dígitos hexadecimales o el UUID completo.");
}

export function receptionScaleFormat(values = {}) {
  const format = { ...defaults };
  const choices = {
    unit: ["kg", "g", "lb", "oz"], decimals: ["0", "1", "2", "3"],
    order: ["normal", "reverse"], transmission: ["continuous", "single"],
    encoding: ["auto", "utf-8", "utf-16le", "utf-16be"], framing: ["auto", "line", "equal", "fixed", "ble"]
  };
  for (const [name, options] of Object.entries(choices)) {
    if (options.includes(String(values[name]))) format[name] = String(values[name]);
  }
  const width = Number(values.width ?? defaults.width);
  if (format.framing === "fixed" && (!Number.isInteger(width) || width < 1 || width > 128)) {
    throw new Error("Indica cuántos caracteres envía la balanza por peso, entre 1 y 128.");
  }
  if (format.framing === "fixed") format.width = String(width);
  format.service = bluetoothUuid(values.service);
  format.characteristic = bluetoothUuid(values.characteristic);
  if (Boolean(format.service) !== Boolean(format.characteristic)) {
    throw new Error("Completa ambos UUID de Bluetooth o deja los dos en blanco.");
  }
  return format;
}

function normalizeDigits(value, format) {
  let digits = format.order === "reverse" ? [...value].reverse().join("") : value;
  if (/^\d{1,3}(?:\.\d{3})+,\d+$/.test(digits)) digits = digits.replaceAll(".", "");
  if (/^\d{1,3}(?:,\d{3})+\.\d+$/.test(digits)) digits = digits.replaceAll(",", "");
  if (!/^\d+(?:[.,]\d+)?$/.test(digits)) return null;
  if (!/[.,]/.test(digits) && Number(format.decimals)) {
    const cut = -Number(format.decimals);
    digits = digits.padStart(1 - cut, "0");
    digits = digits.slice(0, cut) + "." + digits.slice(cut);
  }
  return digits.replace(",", ".");
}

// Detectar una marca de orden de bytes o caracteres ASCII de 16 bits antes
// de tratar los ceros intercalados como separadores de mensajes.
function scaleDecoder(encoding) {
  if (encoding !== "auto") return new TextDecoder(encoding);
  let decoder;
  let prefix = new Uint8Array();
  return {
    decode(chunk, options) {
      if (decoder) return decoder.decode(chunk, options);
      const bytes = prefix.length ? new Uint8Array([...prefix, ...chunk]) : chunk;
      const [first, second] = bytes;
      if (bytes.length === 1 && first > 0 && first < 128) return String.fromCharCode(first);
      if (bytes.length < 2 || ((first === 0 || second === 0) && bytes.length < 6)) {
        prefix = bytes.slice();
        return "";
      }
      const zeros = index => bytes[index] === 0 && bytes[index + 2] === 0 && bytes[index + 4] === 0;
      let detected = "utf-8";
      if ((first === 0xff && second === 0xfe) || zeros(1)) detected = "utf-16le";
      else if ((first === 0xfe && second === 0xff) || zeros(0)) detected = "utf-16be";
      decoder = new TextDecoder(detected);
      return decoder.decode(bytes, options);
    }
  };
}

// Conserva la trama para auditoría. Solo se normaliza la copia que se interpreta.
export function parseReceptionScaleText(rawText, format = defaults, { idle = false } = {}) {
  const invalid = { rawText, weightKg: null, rejectionReason: "invalid", stableHint: false };
  let text = String(rawText ?? "").normalize("NFKC").trim().replace(/[−–—]/g, "-");
  if (!text || /[\u0000-\u0008\u000b-\u001f\ufffd]/.test(text)
    || /\b(?:O[LVR]|O-?LOAD|ERR(?:OR)?\d*|SOBRECARGA|INVALID|SIN SEÑAL|LOW BAT)\b/i.test(text)
    || /\d\s*-\s*$|[.,]{2}|[.,]$|\d:[0-9]/.test(text)) return invalid;

  text = text
    .replace(/\b(?:ID|PLU|PRECIO|PRICE|IMPORTE|TOTAL|TICKET|P\/U)\s*[:=]?\s*[$€]?\s*\d+(?:[.,]\d+)*\b/gi, " ")
    .replace(/\b([GNT])\.\s*W\.?/gi, "$1W ")
    .replace(/\b(?:TAR|TR|T|PT)\b/gi, "TARE")
    .replace(/\bN\b/gi, "NET")
    .replace(/(^|[,;])\s*G(?=\s*[:=,])/gi, "$1GROSS")
    .replace(/\b(ST|US|GS|NT|NW|GW|TW|NETO?|GROSS|BRUTO|TARE|TARA|PESO|WT)\s*,\s*(?=\d)/gi, "$1 ")
    .replace(/(\d)\s*[,;]\s*(?=(?:kg|g|lb|oz)\b)/gi, "$1 ")
    .replace(/(^|[\s+:=])([.,])(?=\d)/g, (_, prefix, separator) => prefix + "0" + separator)
    .replace(/\b(kgs?|grs?|g|lbs?|oz)\s*[:=]?\s*([+-]?\s*\d+(?:[.,]\d+)*)$/i, "$2 $1");
  if (/\d\s*[.,]\s*(?:$|[.,])|\d\s*(?:%|\/)|[$€]/.test(text)) return invalid;

  let count = 0;
  let malformed = false;
  const field = /(\d+(?:[.,]\d+)*)(?:\s*(kilogramos?|kgs?|kilos?|libras?|lbs?|gramos?|grs?|g|onzas?|oz)\b)?/gi;
  const normalized = text.replace(field, (match, digits, suffix, offset) => {
    const value = normalizeDigits(digits, format);
    const unit = (suffix || format.unit).toLowerCase();
    const before = text.slice(0, offset);
    const after = text.slice(offset + match.length);
    count++;
    if (!value || /[.,]$/.test(before) || /^\.(?!\d)/.test(after) || /^\s*-/.test(after)) malformed = true;
    if (!suffix && /^[a-z]/i.test(after)) malformed = true;
    if (/^(?:oz|onza)/.test(unit)) return (Number(value) * 0.028349523125).toFixed(9) + " kg";
    return value + " " + (unit === "grs" ? "g" : unit);
  });
  if (!count || malformed) return invalid;

  // Rechazar números auxiliares y campos sin identificar, en lugar de tomar
  // el último número de una etiqueta, un importe o una trama dañada.
  const roles = text.match(/\b(?:NETO?|NT|NW|GROSS|BRUTO|GS|GW|TARE|TARA|TW)\b/gi) || [];
  if (count > 1 && roles.length !== count) return invalid;
  const labels = text.replace(field, "").replace(/\b(?:ST|US|S|D|I|U|STABLE|ESTABLE|UNSTABLE|INESTABLE|MOTION|MOVING|DYNAMIC|DINAMICO|NETO?|NT|NW|GROSS|BRUTO|GS|GW|TARE|TARA|TW|PESO|PESADA|WEIGHT|WT|W|BALANZA|KG)\b/gi, "");
  if (/[^\s,;:=+*#\-()[\]<>]/.test(labels)) return invalid;

  const parsed = parseRetailScalePayload(normalized);
  if (!Number.isFinite(parsed.weightKg) || parsed.weightKg > 999999999.999) {
    return { ...invalid, rejectionReason: parsed.rejectionReason || "invalid" };
  }
  // Una pausa por sí sola no garantiza que el número esté completo.
  if (format.transmission === "single" && parsed.stableHint === null) parsed.stableHint = true;
  else if (idle && format.transmission !== "single" && !/(?:kgs?|g|grs?|lbs?|oz)$/i.test(text)) parsed.stableHint = false;
  return { ...parsed, rawText };
}

function storedJson(storage, key) {
  try {
    return JSON.parse(storage?.getItem(key) || "null");
  } catch {
    return null;
  }
}

function formatForMode(mode, values = {}) {
  if (mode === "ble") return receptionScaleFormat(values);
  return receptionScaleFormat({
    ...values, service: "", characteristic: "", framing: values.framing === "ble" ? "auto" : values.framing
  });
}

export function receptionScalePreferences(branchId, configuration, local) {
  const serialKey = "sistema-pollos-product-reception-scale-v1-branch-" + branchId;
  const bleKey = serialKey + "-ble";
  const modeKey = serialKey + "-mode";
  const memory = new Map();
  let persistent = true;
  const storage = {
    getItem(key) {
      if (persistent) {
        try {
          const value = (local ?? globalThis.localStorage).getItem(key);
          memory.set(key, value);
          return value;
        } catch {
          persistent = false;
        }
      }
      return memory.get(key);
    },
    setItem(key, value) {
      memory.set(key, value);
      if (!persistent) return;
      try {
        (local ?? globalThis.localStorage).setItem(key, value);
      } catch {
        persistent = false;
      }
    }
  };
  let serialDefaults;
  try {
    serialDefaults = normalizeRetailSerialOptions(configuration);
  } catch {
    serialDefaults = normalizeRetailSerialOptions();
  }
  let mode = storage.getItem(modeKey);
  if (mode !== "ble" && mode !== "serial") {
    // La clave original pasa a ser la de serial. Si antes se usaba BLE,
    // trasladar el equipo sin perder los parámetros del puerto. Solo se
    // consulta despacho 1 cuando recepción todavía no tiene preferencia.
    const previousKey = storage.getItem(serialKey) == null ? productDispatchStation(1).scaleKey(branchId) : serialKey;
    const previous = storedJson(storage, previousKey);
    if (previous?.autoConnectMode === "ble") storage.setItem(bleKey, JSON.stringify(previous));
    const serial = previous?.autoConnectMode === "serial"
      ? previous : { serialOptions: previous?.serialOptions || serialDefaults };
    storage.setItem(serialKey, JSON.stringify(serial));
    const sharedFormat = storedJson(storage, serialKey + "-format");
    if (sharedFormat) storage.setItem(bleKey + "-format", JSON.stringify(sharedFormat));
    mode = previous?.autoConnectMode || String(configuration?.connectionMode).toLowerCase();
    mode = mode === "ble" ? "ble" : "serial";
    storage.setItem(modeKey, mode);
  }
  function profileKey() {
    return mode === "ble" ? bleKey : serialKey;
  }
  function loadFormat() {
    try {
      return formatForMode(mode, storedJson(storage, profileKey() + "-format") || {});
    } catch {
      return receptionScaleFormat();
    }
  }
  const bleSession = {};
  return {
    serialDefaults,
    get mode() { return mode; },
    selectMode(value) {
      if (value !== "ble" && value !== "serial") throw new Error("Elige BLE o Serial para la balanza.");
      mode = value;
      storage.setItem(modeKey, mode);
    },
    get format() { return loadFormat(); },
    get persistent() { return persistent; },
    saveFormat(values) {
      storage.setItem(profileKey() + "-format", JSON.stringify(formatForMode(mode, values)));
    },
    createController(options = {}) {
      // No registrar eventos ni abrir selectores del otro transporte.
      const browser = options.navigator ?? globalThis.navigator;
      const navigator = mode === "ble" ? { bluetooth: browser?.bluetooth } : { serial: browser?.serial };
      const format = loadFormat();
      const bleProfiles = [...RETAIL_SCALE_BLE_PROFILES];
      if (format.service) {
        bleProfiles.unshift({
          id: "custom-text", label: "Bluetooth de texto", service: format.service,
          characteristics: [format.characteristic], parser: "text"
        });
      }
      return new RetailScaleController({
        ...options, navigator, storage, storageKey: profileKey(), bleProfiles,
        bleSession: mode === "ble" ? bleSession : null, requireUniquePort: true,
        textProtocol: {
          createDecoder: () => scaleDecoder(format.encoding),
          delimiter: format.framing === "equal" ? /[\r\n\x00\x02-\x04=]/ : /[\r\n\x00\x02-\x04\x1c-\x1e]/,
          idleMs: format.framing === "auto" ? 250 : 0,
          blePacket: format.framing === "ble",
          width: format.framing === "fixed" ? Number(format.width) : 0,
          parse: (frame, options) => parseReceptionScaleText(frame, format, options)
        }
      });
    }
  };
}

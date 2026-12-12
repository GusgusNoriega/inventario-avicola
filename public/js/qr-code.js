const LOW_ECC_BLOCKS = Object.freeze({
  1: [{ count: 1, total: 26, data: 19 }],
  2: [{ count: 1, total: 44, data: 34 }],
  3: [{ count: 1, total: 70, data: 55 }],
  4: [{ count: 1, total: 100, data: 80 }],
  5: [{ count: 1, total: 134, data: 108 }],
  6: [{ count: 2, total: 86, data: 68 }],
  7: [{ count: 2, total: 98, data: 78 }],
  8: [{ count: 2, total: 121, data: 97 }],
  9: [{ count: 2, total: 146, data: 116 }],
  10: [
    { count: 2, total: 86, data: 68 },
    { count: 2, total: 87, data: 69 }
  ]
});

const ALIGNMENT_POSITIONS = Object.freeze({
  2: [6, 18],
  3: [6, 22],
  4: [6, 26],
  5: [6, 30],
  6: [6, 34],
  7: [6, 22, 38],
  8: [6, 24, 42],
  9: [6, 26, 46],
  10: [6, 28, 50]
});

function appendBits(target, value, length) {
  for (let index = length - 1; index >= 0; index--) target.push((value >>> index) & 1);
}

function bytesToDataCodewords(bytes, version) {
  const blocks = LOW_ECC_BLOCKS[version];
  const dataCapacity = blocks.reduce((sum, block) => sum + block.count * block.data, 0);
  const bits = [];

  // ECI 26 marks UTF-8 so accented product names survive a QR scan.
  appendBits(bits, 0x7, 4);
  appendBits(bits, 26, 8);
  appendBits(bits, 0x4, 4);
  appendBits(bits, bytes.length, version <= 9 ? 8 : 16);
  for (const byte of bytes) appendBits(bits, byte, 8);

  const capacityBits = dataCapacity * 8;
  if (bits.length > capacityBits) return null;
  appendBits(bits, 0, Math.min(4, capacityBits - bits.length));
  while (bits.length % 8) bits.push(0);

  const codewords = [];
  for (let offset = 0; offset < bits.length; offset += 8) {
    let byte = 0;
    for (let index = 0; index < 8; index++) byte = (byte << 1) | bits[offset + index];
    codewords.push(byte);
  }

  for (let pad = 0; codewords.length < dataCapacity; pad++) {
    codewords.push(pad % 2 === 0 ? 0xEC : 0x11);
  }
  return codewords;
}

function gfMultiply(left, right) {
  let result = 0;
  for (let bit = 7; bit >= 0; bit--) {
    result = (result << 1) ^ ((result >>> 7) * 0x11D);
    result ^= ((right >>> bit) & 1) * left;
  }
  return result;
}

function reedSolomonGenerator(degree) {
  let polynomial = [1];
  let root = 1;
  for (let index = 0; index < degree; index++) {
    const next = Array(polynomial.length + 1).fill(0);
    polynomial.forEach((coefficient, offset) => {
      next[offset] ^= coefficient;
      next[offset + 1] ^= gfMultiply(coefficient, root);
    });
    polynomial = next;
    root = gfMultiply(root, 2);
  }
  return polynomial;
}

function reedSolomonRemainder(data, degree) {
  const generator = reedSolomonGenerator(degree);
  const remainder = Array(degree).fill(0);
  for (const byte of data) {
    const factor = byte ^ remainder.shift();
    remainder.push(0);
    for (let index = 0; index < degree; index++) {
      remainder[index] ^= gfMultiply(generator[index + 1], factor);
    }
  }
  return remainder;
}

function addErrorCorrection(dataCodewords, version) {
  const specs = LOW_ECC_BLOCKS[version].flatMap((group) => Array(group.count).fill(group));
  const blocks = [];
  let offset = 0;
  for (const spec of specs) {
    const data = dataCodewords.slice(offset, offset + spec.data);
    offset += spec.data;
    blocks.push({ data, ecc: reedSolomonRemainder(data, spec.total - spec.data) });
  }

  const result = [];
  const maxDataLength = Math.max(...blocks.map((block) => block.data.length));
  const maxEccLength = Math.max(...blocks.map((block) => block.ecc.length));
  for (let index = 0; index < maxDataLength; index++) {
    for (const block of blocks) if (index < block.data.length) result.push(block.data[index]);
  }
  for (let index = 0; index < maxEccLength; index++) {
    for (const block of blocks) if (index < block.ecc.length) result.push(block.ecc[index]);
  }
  return result;
}

function formatBits(mask) {
  const data = (1 << 3) | mask; // Error correction level L uses format bits 01.
  let remainder = data << 10;
  for (let index = 14; index >= 10; index--) {
    if (((remainder >>> index) & 1) !== 0) remainder ^= 0x537 << (index - 10);
  }
  return ((data << 10) | remainder) ^ 0x5412;
}

function createMatrix(version, codewords) {
  const size = version * 4 + 17;
  const modules = Array.from({ length: size }, () => Array(size).fill(false));
  const reserved = Array.from({ length: size }, () => Array(size).fill(false));
  const setFunction = (x, y, dark) => {
    if (x < 0 || y < 0 || x >= size || y >= size) return;
    modules[y][x] = Boolean(dark);
    reserved[y][x] = true;
  };

  const addFinder = (centerX, centerY) => {
    for (let dy = -4; dy <= 4; dy++) {
      for (let dx = -4; dx <= 4; dx++) {
        const x = centerX + dx;
        const y = centerY + dy;
        const finderX = dx + 3;
        const finderY = dy + 3;
        const inFinder = finderX >= 0 && finderX <= 6 && finderY >= 0 && finderY <= 6;
        const outer = finderX === 0 || finderX === 6 || finderY === 0 || finderY === 6;
        const center = finderX >= 2 && finderX <= 4 && finderY >= 2 && finderY <= 4;
        setFunction(x, y, inFinder && (outer || center));
      }
    }
  };

  addFinder(3, 3);
  addFinder(size - 4, 3);
  addFinder(3, size - 4);

  for (let index = 8; index < size - 8; index++) {
    setFunction(6, index, index % 2 === 0);
    setFunction(index, 6, index % 2 === 0);
  }

  for (const centerY of ALIGNMENT_POSITIONS[version] || []) {
    for (const centerX of ALIGNMENT_POSITIONS[version] || []) {
      const corner = (centerX === 6 && centerY === 6)
        || (centerX === size - 7 && centerY === 6)
        || (centerX === 6 && centerY === size - 7);
      if (corner) continue;
      for (let dy = -2; dy <= 2; dy++) {
        for (let dx = -2; dx <= 2; dx++) {
          const distance = Math.max(Math.abs(dx), Math.abs(dy));
          setFunction(centerX + dx, centerY + dy, distance !== 1);
        }
      }
    }
  }

  if (version >= 7) {
    let remainder = version;
    for (let index = 0; index < 12; index++) {
      remainder = (remainder << 1) ^ ((remainder >>> 11) * 0x1F25);
    }
    const versionInformation = (version << 12) | remainder;
    for (let index = 0; index < 18; index++) {
      const dark = ((versionInformation >>> index) & 1) !== 0;
      const x = size - 11 + (index % 3);
      const y = Math.floor(index / 3);
      setFunction(x, y, dark);
      setFunction(y, x, dark);
    }
  }

  const format = formatBits(0);
  for (let index = 0; index < 15; index++) {
    const dark = ((format >>> index) & 1) !== 0;
    let x;
    let y;
    if (index < 6) {
      x = 8;
      y = index;
    } else if (index < 8) {
      x = 8;
      y = index + 1;
    } else {
      x = 8;
      y = size - 15 + index;
    }
    setFunction(x, y, dark);

    if (index < 8) {
      x = size - 1 - index;
      y = 8;
    } else {
      x = 14 - index;
      y = 8;
    }
    setFunction(x, y, dark);
  }
  setFunction(8, size - 8, true);

  const dataBits = codewords.flatMap((byte) => {
    const byteBits = [];
    appendBits(byteBits, byte, 8);
    return byteBits;
  });
  let bitIndex = 0;
  let upward = true;
  for (let right = size - 1; right >= 1; right -= 2) {
    if (right === 6) right--;
    for (let vertical = 0; vertical < size; vertical++) {
      const y = upward ? size - 1 - vertical : vertical;
      for (let offset = 0; offset < 2; offset++) {
        const x = right - offset;
        if (reserved[y][x]) continue;
        let dark = dataBits[bitIndex++] === 1;
        if ((x + y) % 2 === 0) dark = !dark; // Mask pattern 0.
        modules[y][x] = dark;
      }
    }
    upward = !upward;
  }

  return modules;
}

export function createQrSvg(payload) {
  const bytes = new TextEncoder().encode(String(payload ?? ""));
  let version = 0;
  let dataCodewords = null;
  for (let candidate = 1; candidate <= 10; candidate++) {
    const encoded = bytesToDataCodewords(bytes, candidate);
    if (encoded) {
      version = candidate;
      dataCodewords = encoded;
      break;
    }
  }
  if (!dataCodewords) throw new RangeError("La información del ticket supera la capacidad del código QR.");

  const modules = createMatrix(version, addErrorCorrection(dataCodewords, version));
  const size = modules.length;
  const path = [];
  for (let y = 0; y < size; y++) {
    for (let x = 0; x < size; x++) {
      if (modules[y][x]) path.push(`M${x + 4} ${y + 4}h1v1h-1z`);
    }
  }
  const viewSize = size + 8;
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${viewSize} ${viewSize}" role="img" aria-label="Código QR del ticket de recepción" shape-rendering="crispEdges"><rect width="${viewSize}" height="${viewSize}" fill="#fff"/><path d="${path.join("")}" fill="#000"/></svg>`;
}

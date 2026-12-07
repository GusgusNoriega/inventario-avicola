import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { buildProductDispatchCustomerDisplayPayload } from "../../public/js/product-dispatch-customer-display.js";
import {
  PRODUCT_DISPATCH_SCALE_CODE_2,
  PRODUCT_DISPATCH_SCALE_CODE_2B,
  productDispatchStation,
  productScaleNumber
} from "../../public/js/despacho-productos-despacho-utils.js";

function readProjectFile(path) {
  return readFileSync(new URL(path, import.meta.url), "utf8");
}

const dispatchSource = readProjectFile("../../public/js/despacho-productos-despacho.js");
const dispatchView = readProjectFile("../../resources/views/despacho-productos-despacho.blade.php");
const productDisplayContract = readProjectFile("../../public/js/product-dispatch-customer-display.js");
const customerDisplay2Source = readProjectFile("../../public/js/despacho-productos-pantalla-cliente-2.js");
const customerDisplay2View = readProjectFile("../../resources/views/despacho-productos-pantalla-cliente-2.blade.php");
const customerDisplay2Styles = readProjectFile("../../public/css/despacho-productos-pantalla-cliente-2.css");
const customerDisplay1Source = readProjectFile("../../public/js/despacho-productos-pantalla-cliente.js");
const customerDisplay1View = readProjectFile("../../resources/views/despacho-productos-pantalla-cliente.blade.php");
const routes = readProjectFile("../../routes/web.php");

test("los códigos internos del puesto 2 se presentan como balanzas 1 y 2", () => {
  const station1 = productDispatchStation(1);
  const station2 = productDispatchStation(2);

  assert.deepEqual(station2.scaleCodes, [PRODUCT_DISPATCH_SCALE_CODE_2, PRODUCT_DISPATCH_SCALE_CODE_2B]);
  assert.equal(productScaleNumber(station2.scaleCodes[0]), "1");
  assert.equal(productScaleNumber(station2.scaleCodes[1]), "2");
  assert.equal(productScaleNumber(station1.scaleCodes[0]), "");
});

test("el contrato de la pantalla conserva solo los números de balanza 1 y 2", () => {
  const payload = (selectedScaleNumber) => buildProductDispatchCustomerDisplayPayload({
    branchId: "sucursal-1",
    userId: "usuario-1",
    producerId: "puesto-2",
    selectedScaleNumber
  });

  assert.equal(payload(1).selectedScaleNumber, 1);
  assert.equal(payload(2).selectedScaleNumber, 2);
  assert.equal(payload(3).selectedScaleNumber, undefined);
});

test("Despacho 2 publica la balanza elegida y la pantalla cliente 2 muestra su número", () => {
  assert.match(dispatchView, /@if \(\$secondStation\)[\s\S]*?@foreach \(\[1, 2\] as \$index => \$scaleNumber\)/);
  assert.match(dispatchView, /Balanza \{\{ \$scaleNumber \}\}/);
  assert.match(dispatchSource, /selectedScaleNumber: state\.activeScaleIndex \+ 1/);
  assert.match(dispatchSource, /async function loadCatalog\(\)[\s\S]*?configureProductScaleForCurrentBranch\(\)[\s\S]*?void restoreScale\(\)/);
  assert.match(dispatchSource, /window\.addEventListener\("focus",\s*\(\)\s*=>\s*\{\s*if\s*\(stationNumber !== 2 \|\| state\.loading \|\| !ownsDispatchStation\(\)\) return;\s*void restoreScale\(\);/);
  assert.match(productDisplayContract, /selectedScaleNumber/);
  assert.match(customerDisplay2View, /id="productCustomerDisplayLiveHeading">Balanza/);
  assert.match(customerDisplay2Source, /Number\(payload\.selectedScaleNumber\)/);
  assert.match(customerDisplay2Source, /elements\.liveHeading\.textContent = hasSelectedScaleNumber[\s\S]*?`Balanza \$\{selectedScaleNumber\}`/);
  assert.match(customerDisplay2Styles, /\.pdcd-live-heading span \{[^}]*font-size:/);
  assert.doesNotMatch(customerDisplay2View, /productCustomerDisplaySelectedScale/);
  assert.match(routes, /Route::view\('\/despacho-productos\/despacho-2\/pantalla-cliente', 'despacho-productos-pantalla-cliente-2'/);
});

test("la pantalla cliente 2 mantiene su vista propia y la pantalla 1 conserva sus archivos", () => {
  assert.match(customerDisplay2View, /despacho-productos-pantalla-cliente-2\.css/);
  assert.match(customerDisplay2View, /despacho-productos-pantalla-cliente-2\.js/);
  assert.match(customerDisplay1View, /despacho-productos-pantalla-cliente\.css/);
  assert.match(customerDisplay1View, /despacho-productos-pantalla-cliente\.js/);
  assert.doesNotMatch(customerDisplay1Source, /productCustomerDisplaySelectedScale|selectedScaleNumber/);
  assert.match(routes, /Route::view\('\/despacho-productos\/pantalla-cliente', 'despacho-productos-pantalla-cliente'/);
});

test("la pantalla cliente 2 conserva precio unitario, bruto, tara, neto e importes", () => {
  assert.match(customerDisplay2View, /id="productCustomerDisplayCurrentProductPrice"/);
  assert.match(customerDisplay2View, /id="productCustomerDisplayGrossWeight"/);
  assert.match(customerDisplay2View, /id="productCustomerDisplayTare"/);
  assert.match(customerDisplay2View, /id="productCustomerDisplayLiveNet"/);
  assert.match(customerDisplay2View, /id="productCustomerDisplayLiveAmount"/);
  assert.match(customerDisplay2View, /id="productCustomerDisplayListAmount"/);
  assert.match(customerDisplay2Source, /currentProductPrice\.hidden = !product \|\| !showCurrentProductPrice/);
  assert.match(customerDisplay2Source, /elements\.grossWeight\.textContent =/);
  assert.match(customerDisplay2Source, /elements\.tare\.textContent =/);
  assert.match(customerDisplay2Source, /elements\.liveAmount\.textContent =/);
  assert.match(customerDisplay2Source, /elements\.listAmount\.textContent = listAmount/);
  assert.match(customerDisplay2Source, /renderRows\(activeList\.rows, currency\)/);
});

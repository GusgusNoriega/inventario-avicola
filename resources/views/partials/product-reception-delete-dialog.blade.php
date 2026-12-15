<dialog id="prdDialog" class="prd-dialog" aria-labelledby="prdTitle" aria-describedby="prdNotice">
  <div class="prd-body">
    <header>
      <small>Recepción mayorista</small>
      <h2 id="prdTitle">Eliminar ticket de recepción</h2>
    </header>
    <div class="prd-ticket">
      <div><strong id="prdProduct"></strong><strong id="prdWeight"></strong></div>
      <span id="prdCode"></span>
      <div><span>Código de barras</span><b id="prdBarcode"></b></div>
    </div>
    <p id="prdNotice"></p>
    <p id="prdError" role="alert" hidden></p>
    <div class="prd-actions">
      <button id="prdCancel" type="button" autofocus>Cancelar</button>
      <button id="prdConfirm" type="button">Eliminar ticket</button>
    </div>
  </div>
</dialog>

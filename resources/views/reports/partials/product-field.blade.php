<fieldset class="report-products report-wide">
  <legend>Productos <span>Elige uno o varios</span></legend>
  <div class="report-product-options">
    @foreach($reportProducts as $product)
      <label class="fin-check">
        <input type="checkbox" name="producto_id[]" value="{{ $product->id }}">
        <span>{{ $product->nombre }}</span>
      </label>
    @endforeach
  </div>
  <div class="report-product-status">
    <span role="status">Sin selección se incluyen todos los productos.</span>
    <button type="button" hidden>Limpiar selección</button>
  </div>
</fieldset>

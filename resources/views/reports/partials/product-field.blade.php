<label class="fin-field report-wide">
  <span>Tipo de producto</span>
  <select name="producto_id">
    <option value="">Todos los productos</option>
    @foreach($reportProducts as $product)
      <option value="{{ $product->id }}">{{ $product->nombre }}</option>
    @endforeach
  </select>
</label>

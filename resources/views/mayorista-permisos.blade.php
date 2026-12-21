<!doctype html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  @include('partials.pwa')
  <title>Permisos de precios | Mayorista 1</title>
  <link rel="stylesheet" href="{{ asset('css/mayorista-reporte.css') }}?v={{ filemtime(public_path('css/mayorista-reporte.css')) }}">
</head>
<body>
  <main class="permissions">
    <header>
      <div>
        <a class="back" href="{{ route('mayorista.reporte') }}">← Volver al reporte</a>
        <h1>Permisos de precios</h1>
        <p>Despacho mayorista 1 · Selecciona los productos que cada rol puede ver y editar.</p>
      </div>
    </header>
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<p role="alert">Revisa los roles y los productos seleccionados.</p>@endif
    <form class="panel" action="{{ route('mayorista.permisos.guardar') }}" method="post">
      @csrf
      @method('PUT')
      <div class="heading">
        <h2>Productos por rol</h2>
        <p>Cada marca habilita el precio en el reporte, el PDF y los tickets. En despacho permite cambiarlo al editar una pesada. Si una persona tiene varios roles, se suman sus permisos.</p>
      </div>
      <div class="scroll" role="region" aria-label="Precios por rol" tabindex="0">
        <table>
          <thead>
            <tr>
              <th scope="col">Rol</th>
              @foreach ($products as $product)<th scope="col">{{ $product->nombre }}</th>@endforeach
            </tr>
          </thead>
          @foreach ($roles as $role)
            <tbody>
              <tr>
                <th scope="row">
                  {{ $role->nombre }}
                  <input type="hidden" name="roles[{{ $role->id }}][id]" value="{{ $role->id }}">
                </th>
                @foreach ($products as $product)
                  <td>
                    <label>
                      <input type="checkbox" name="roles[{{ $role->id }}][products][]" value="{{ $product->id }}"
                        aria-label="{{ $role->nombre }} · {{ $product->nombre }}"
                        @checked($role->wholesalePriceProducts->contains($product))>
                    </label>
                  </td>
                @endforeach
              </tr>
            </tbody>
          @endforeach
        </table>
      </div>
      <footer>
        <p>El acceso al reporte y al puesto se asigna en Usuarios y roles.</p>
        <button class="primary" type="submit">Guardar permisos</button>
      </footer>
    </form>
  </main>
</body>
</html>

<!doctype html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Reporte de despacho</title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; min-height: 100dvh; padding: 20px; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; color: #142d24; background: #edf5f1; }
    main { width: min(100%, 410px); border-radius: 20px; padding: 32px 26px; background: white; border: 1px solid #d1e3db; box-shadow: 0 12px 30px #1237260d; }
    svg { width: 42px; height: 42px; color: #157349; }
    h1 { margin: 14px 0 10px; font-size: 1.5rem; line-height: 1.2; }
    p { margin: 0; color: #486459; }
    button { width: 100%; margin-top: 24px; padding: 14px; border: none; border-radius: 10px; background: #12643f; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  </style>
</head>
<body>
  <main>
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" aria-hidden="true">
      <path d="M5 2h9l5 5v15H5zM14 2v6h5M8 12h8M8 16h6"/>
    </svg>
    @if ($available)
      <h1>Tu reporte de despacho</h1>
      <p>Este enlace permite una sola descarga. Guarda el PDF en tu dispositivo para consultarlo después.</p>
      <form method="post">
        @csrf
        <button type="submit">Descargar PDF</button>
      </form>
    @else
      <h1>Enlace no disponible</h1>
      <p>El enlace ya se usó, venció o el reporte cambió. Solicita un nuevo enlace a quien te lo envió.</p>
    @endif
  </main>
</body>
</html>

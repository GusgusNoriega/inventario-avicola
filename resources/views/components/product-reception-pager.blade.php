@props(['target', 'label'])

<nav id="{{ $target }}Pages" class="pr-pages" aria-label="{{ $label }}" hidden>
  <button type="button" aria-controls="{{ $target }}" aria-label="Página anterior">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>
    <span>Anterior</span>
  </button>
  <span class="pr-page-range" aria-live="polite"></span>
  <button type="button" aria-controls="{{ $target }}" aria-label="Página siguiente">
    <span>Siguiente</span>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
  </button>
</nav>

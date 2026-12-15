// Cada cuadrícula define su altura de fila y sus columnas en CSS.
export function bindReceptionPager(grid, renderItem) {
  const controls = document.getElementById(`${grid.id}Pages`);
  const [previous, next] = controls.querySelectorAll("button");
  const range = controls.querySelector(".pr-page-range");
  let items = [];
  let pageSize = 1;
  let anchor = 0;

  function capacity() {
    const styles = getComputedStyle(grid);
    const row = parseFloat(styles.gridAutoRows);
    const gap = parseFloat(styles.rowGap);
    const columns = styles.gridTemplateColumns.split(" ").length;
    const height = grid.getBoundingClientRect().height;
    return columns * Math.max(1, Math.floor((height + gap) / (row + gap)));
  }

  function showPage(step = 0) {
    // Conservar la referencia elegida al abrir y cerrar el resultado de un escaneo.
    const start = (Math.floor(anchor / pageSize) + step) * pageSize;
    if (step) anchor = start;
    const end = Math.min(start + pageSize, items.length);
    grid.innerHTML = items.slice(start, end).map(item => renderItem(item)).join("");
    controls.hidden = items.length <= pageSize;
    range.textContent = `${start + 1}–${end} de ${items.length}`;
    previous.disabled = start === 0;
    next.disabled = end === items.length;
  }

  previous.addEventListener("click", () => showPage(-1));
  next.addEventListener("click", () => showPage(1));

  // Mostrar u ocultar los botones también cambia el alto de la lista.
  function resize() {
    if (!items.length || !grid.clientHeight) return;
    const size = capacity();
    if (size === pageSize) return;
    pageSize = size;
    showPage();
  }
  const observer = new ResizeObserver(() => requestAnimationFrame(resize));
  observer.observe(grid);

  return function render(newItems, emptyMarkup, { reset = true } = {}) {
    items = newItems;
    if (reset || anchor >= items.length) anchor = 0;
    if (!items.length) {
      grid.innerHTML = emptyMarkup;
      controls.hidden = true;
      return;
    }
    pageSize = capacity();
    showPage();
  };
}

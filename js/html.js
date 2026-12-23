// Small helpers to turn coloured cells into HTML.

export const escapeHtml = (s) =>
  String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);

// The colours a cell may have: any colour written as #rgb, #rrggbb or
// #rrggbbaa. That is every colour the game draws (millions of them), and
// nothing else: no names, url(), ";" or quotes can reach the style attribute,
// even if one day a colour comes from something a player typed.
const SAFE_COLOR = /^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i;
const safeColor = (c) => (typeof c === 'string' && SAFE_COLOR.test(c) ? c : null);

export function cellsToHtml(row) {
  return row
    .map((cell) => {
      const fg = safeColor(cell.fg);
      const bg = safeColor(cell.bg);
      if (!fg && !bg) return escapeHtml(cell.ch);
      const style = `${fg ? `color:${fg};` : ''}${bg ? `background:${bg};` : ''}`;
      return `<span style="${style}">${escapeHtml(cell.ch)}</span>`;
    })
    .join('');
}

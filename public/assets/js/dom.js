// dom.js — find matching elements inside a swapped root (an htmx fragment or the body).
export function scan(root, selector) {
    const found = [];
    if (root.nodeType === 1 && root.matches(selector)) found.push(root);
    root.querySelectorAll?.(selector).forEach((el) => found.push(el));
    return found;
}

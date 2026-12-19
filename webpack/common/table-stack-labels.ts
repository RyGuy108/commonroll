/**
 * Fills in data-label on the cells of every `.table-stack-md-down` or
 * `.table-stack-xs-down` table from its header row, so a server-rendered or
 * script-added row unrolls into a labeled card on small screens
 * (_ui-components.scss) without each page repeating its column names. A cell
 * that already has a data-label keeps it.
 */

const SELECTOR = "table.table-stack-md-down, table.table-stack-xs-down";

function headerLabels(table: HTMLTableElement): string[] {
  const headerRow = table.tHead?.rows[0];
  if (!headerRow) return [];
  const labels: string[] = [];
  for (const cell of Array.from(headerRow.cells)) {
    const text = (cell.textContent ?? "").replace(/\s+/g, " ").replace(/\*/g, "").trim();
    for (let i = 0; i < cell.colSpan; i++) labels.push(text);
  }
  return labels;
}

function labelTable(table: HTMLTableElement): void {
  const labels = headerLabels(table);
  if (labels.length === 0) return;
  for (const body of Array.from(table.tBodies)) {
    for (const row of Array.from(body.rows)) {
      let column = 0;
      for (const cell of Array.from(row.cells)) {
        if (!cell.hasAttribute("data-label") && labels[column]) {
          cell.setAttribute("data-label", labels[column]);
        }
        column += cell.colSpan;
      }
    }
  }
}

function labelAll(root: ParentNode = document): void {
  for (const table of Array.from(root.querySelectorAll<HTMLTableElement>(SELECTOR))) {
    labelTable(table);
  }
}

function init(): void {
  labelAll();
  // Rows added later (the family editor's "add member", the payment editor's
  // "add fund", paged event rows) get their labels as they arrive.
  new MutationObserver((mutations) => {
    const tables = new Set<HTMLTableElement>();
    for (const mutation of mutations) {
      const target = mutation.target instanceof Element ? mutation.target : null;
      const table = target?.closest<HTMLTableElement>(SELECTOR);
      if (table) tables.add(table);
      for (const node of Array.from(mutation.addedNodes)) {
        if (node instanceof Element) {
          for (const inner of Array.from(node.querySelectorAll<HTMLTableElement>(SELECTOR))) tables.add(inner);
          if (node.matches(SELECTOR)) tables.add(node as HTMLTableElement);
        }
      }
    }
    for (const table of tables) labelTable(table);
  }).observe(document.body, { childList: true, subtree: true });
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", init);
} else {
  init();
}

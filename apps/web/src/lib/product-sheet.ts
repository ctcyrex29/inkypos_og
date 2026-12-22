import type { BackOfficeProduct, CategoryInfo, ProductImportRow } from '@inkypos/core';
import { csvField } from '@/lib/export';
import { parseMoney, parseQty } from '@/lib/api';

/**
 * Products as a spreadsheet (CSV): the template to fill in, an export of the
 * current list (in the same columns, so it can be edited and imported back),
 * and reading a file someone filled in. Excel users save the sheet as
 * "CSV UTF-8"; Google Sheets: File → Download → CSV.
 */

export const SHEET_COLUMNS = [
  'Name', 'SKU', 'Barcodes', 'Price', 'Cost', 'Category', 'Sold by', 'Tax %', 'Tax included', 'Counted as stock', 'For sale', 'Low-stock level', 'Stock on hand',
] as const;

/** Header spellings people use, all mapped to one field. */
const HEADER_ALIASES: Record<string, keyof ProductImportRow> = {
  name: 'name', product: 'name', 'product name': 'name', description: 'name', item: 'name',
  sku: 'sku', code: 'sku', 'item code': 'sku', 'product code': 'sku',
  barcode: 'barcodes', barcodes: 'barcodes', ean: 'barcodes', upc: 'barcodes',
  price: 'price_minor', 'selling price': 'price_minor', 'sale price': 'price_minor', 'unit price': 'price_minor', retail: 'price_minor',
  cost: 'cost_minor', 'cost price': 'cost_minor', 'buying price': 'cost_minor',
  category: 'category', department: 'category', group: 'category',
  'sold by': 'unit', unit: 'unit', uom: 'unit',
  'tax %': 'tax_rate_bp', tax: 'tax_rate_bp', 'tax rate': 'tax_rate_bp', vat: 'tax_rate_bp', 'vat %': 'tax_rate_bp',
  'tax included': 'tax_inclusive', 'counted as stock': 'track_stock', 'track stock': 'track_stock',
  'for sale': 'active', active: 'active',
  'low-stock level': 'reorder_level_milli', 'low stock level': 'reorder_level_milli', 'reorder level': 'reorder_level_milli', reorder: 'reorder_level_milli',
  'stock on hand': 'stock_milli', stock: 'stock_milli', 'on hand': 'stock_milli', qty: 'stock_milli', quantity: 'stock_milli',
};

/** Splits CSV text into rows of cells: quoted cells, "" escapes, commas or semicolons, any line ending, a leading BOM. */
export function parseCsv(text: string): string[][] {
  const src = text.replace(/^\uFEFF/, '');
  const firstLine = src.split(/\r?\n/, 1)[0] ?? '';
  // Excel in many locales saves with semicolons.
  const sep = (firstLine.match(/;/g)?.length ?? 0) > (firstLine.match(/,/g)?.length ?? 0) ? ';' : ',';
  const rows: string[][] = [];
  let row: string[] = [];
  let cell = '';
  let quoted = false;
  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (quoted) {
      if (c === '"' && src[i + 1] === '"') {
        cell += '"';
        i++;
      } else if (c === '"') quoted = false;
      else cell += c;
    } else if (c === '"' && cell === '') quoted = true;
    else if (c === sep) {
      row.push(cell);
      cell = '';
    } else if (c === '\n' || c === '\r') {
      if (c === '\r' && src[i + 1] === '\n') i++;
      row.push(cell);
      rows.push(row);
      row = [];
      cell = '';
    } else cell += c;
  }
  if (cell !== '' || row.length) {
    row.push(cell);
    rows.push(row);
  }
  return rows.filter((r) => r.some((c) => c.trim() !== ''));
}

const yes = new Set(['yes', 'y', 'true', '1', 'on', 'x']);
const no = new Set(['no', 'n', 'false', '0', 'off']);

/** "$1,250.50" or "1 250,50" → 125050; null when it is not an amount. */
function money(text: string): number | null {
  let t = text.replace(/[^\d.,-]/g, '');
  if (t.includes('.') && t.includes(',')) t = t.lastIndexOf(',') > t.lastIndexOf('.') ? t.replace(/\./g, '').replace(',', '.') : t.replace(/,/g, '');
  else if (/,\d{3}$/.test(t)) t = t.replace(/,/g, ''); // 1,250 thousands
  return parseMoney(t);
}

export interface SheetRow {
  /** Line in the file (the header is line 1). */
  line: number;
  row: ProductImportRow;
  /** Problems found while reading the file, before the server checks it. */
  problems: string[];
}

export interface ReadSheet {
  rows: SheetRow[];
  /** Columns that were recognised, and those that were not (ignored). */
  recognised: string[];
  ignored: string[];
}

/** Reads a filled-in sheet into import rows. Blank cells are left out, so they change nothing. */
export function readProductSheet(text: string): ReadSheet {
  const [header = [], ...body] = parseCsv(text);
  const fields = header.map((h) => HEADER_ALIASES[h.trim().toLowerCase().replace(/\s+/g, ' ')] ?? null);
  if (!fields.includes('name') && !fields.includes('sku') && !fields.includes('barcodes')) {
    throw new Error('The first row must name the columns: at least Name, SKU or Barcodes. Download the template to see them.');
  }
  const rows = body.map((cells, i): SheetRow => {
    const row: ProductImportRow = {};
    const problems: string[] = [];
    fields.forEach((field, c) => {
      const raw = (cells[c] ?? '').trim();
      if (!field || raw === '') return;
      const label = header[c]!.trim();
      switch (field) {
        case 'name':
        case 'sku':
        case 'category':
        case 'unit':
        case 'tax_code':
          row[field] = raw;
          break;
        case 'barcodes': {
          const codes = raw.split(/[\s,;|]+/).filter(Boolean);
          // Excel shows long numbers as 6.00123E+12 and saves them that way: the digits are lost.
          if (codes.some((b) => /^\d(\.\d+)?e\+\d+$/i.test(b))) problems.push(`${label}: Excel changed the barcode to ${raw}. Format the column as Text and type it again.`);
          else row.barcodes = codes;
          break;
        }
        case 'price_minor':
        case 'cost_minor': {
          const v = money(raw);
          if (v === null) problems.push(`${label}: "${raw}" is not an amount like 1.20.`);
          else row[field] = v;
          break;
        }
        case 'tax_rate_bp': {
          const v = Number(raw.replace('%', '').replace(',', '.'));
          if (!Number.isFinite(v) || v < 0 || v > 100) problems.push(`${label}: "${raw}" is not a percentage like 15.`);
          else row.tax_rate_bp = Math.round(v * 100);
          break;
        }
        case 'reorder_level_milli':
        case 'stock_milli': {
          const v = parseQty(raw);
          if (v === null) problems.push(`${label}: "${raw}" is not a quantity like 12 or 2.5.`);
          else row[field] = v;
          break;
        }
        case 'tax_inclusive':
        case 'track_stock':
        case 'active': {
          const v = raw.toLowerCase();
          if (yes.has(v)) row[field] = true;
          else if (no.has(v)) row[field] = false;
          else problems.push(`${label}: write yes or no, not "${raw}".`);
          break;
        }
      }
    });
    return { line: i + 2, row, problems };
  });
  return {
    rows,
    recognised: header.filter((_, c) => fields[c]),
    ignored: header.filter((h, c) => !fields[c] && h.trim() !== ''),
  };
}

const minorText = (v: number | null | undefined) => (v == null ? '' : (v / 100).toFixed(2));
const milliText = (v: number | null | undefined) => (v == null ? '' : String(v / 1000));
const yesNo = (v: boolean | undefined) => (v === undefined ? '' : v ? 'yes' : 'no');

function toCsv(rows: (string | number)[][]): string {
  return '\uFEFF' + rows.map((r) => r.map((c) => csvField(c)).join(',')).join('\r\n') + '\r\n';
}

/** The current products in the sheet's columns. Stock on hand is left blank: filling it in sets a new count. */
export function productsToSheet(products: BackOfficeProduct[], categories: CategoryInfo[]): string {
  const cat = new Map(categories.map((c) => [c.id, c.name]));
  return toCsv([
    [...SHEET_COLUMNS],
    ...products.map((p) => [
      p.name, p.sku, p.barcodes.join(' '), minorText(p.unit_price_minor), minorText(p.cost_minor), p.category_id ? (cat.get(p.category_id) ?? '') : '',
      p.unit, String(p.tax_rate_bp / 100), yesNo(p.tax_inclusive), yesNo(p.track_stock), yesNo(p.active), milliText(p.reorder_level_milli), '',
    ]),
  ]);
}

export function sheetTemplate(): string {
  return toCsv([
    [...SHEET_COLUMNS],
    ['White bread 700g', 'BREAD-700', '6001234567890', '1.20', '0.95', 'Bakery', 'each', '15', 'yes', 'yes', 'yes', '10', '24'],
    ['Rice (loose)', '', '', '1.80', '', 'Groceries', 'kg', '15', 'yes', 'yes', 'yes', '', '50'],
  ]);
}

/** Saves text as a file (or hands it to the till app to share). */
export async function saveText(text: string, filename: string, type = 'text/csv;charset=utf-8') {
  const blob = new Blob([text], { type });
  const { insideInkyPosApp, shareFile } = await import('@/lib/native-app');
  if (insideInkyPosApp()) return shareFile(blob, filename);
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

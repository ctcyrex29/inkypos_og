import { parseCsv, productsToSheet, readProductSheet, sheetTemplate } from './product-sheet';

describe('product sheets', () => {
  it('reads quoted cells, semicolons and Windows line endings', () => {
    expect(parseCsv('\uFEFFName,Price\r\n"Bread, white",1.20\r\n"Say ""hi""",2\r\n\r\n')).toEqual([['Name', 'Price'], ['Bread, white', '1.20'], ['Say "hi"', '2']]);
    expect(parseCsv('Name;Price\nMilk;0,95\n')).toEqual([['Name', 'Price'], ['Milk', '0,95']]);
  });

  it('maps common header names and values, leaving blank cells out', () => {
    const sheet = readProductSheet('Product,Selling price,Barcode,VAT %,For sale,Qty,Notes\nBread,"$1,250.50",600 601,15,yes,2.5,ignored\nMilk,,,0,no,,\n');
    expect(sheet.ignored).toEqual(['Notes']);
    expect(sheet.rows[0]!.row).toEqual({ name: 'Bread', price_minor: 125050, barcodes: ['600', '601'], tax_rate_bp: 1500, active: true, stock_milli: 2500 });
    expect(sheet.rows[1]!.row).toEqual({ name: 'Milk', tax_rate_bp: 0, active: false });
    expect(sheet.rows[1]!.line).toBe(3);
  });

  it('spots barcodes Excel turned into numbers like 6.00123E+12, and bad values', () => {
    const sheet = readProductSheet('Name,Barcodes,Price,For sale\nBread,6.00123E+12,cheap,maybe\n');
    expect(sheet.rows[0]!.problems).toEqual([
      'Barcodes: Excel changed the barcode to 6.00123E+12. Format the column as Text and type it again.',
      'Price: "cheap" is not an amount like 1.20.',
      'For sale: write yes or no, not "maybe".',
    ]);
  });

  it('refuses a file without recognisable columns', () => {
    expect(() => readProductSheet('a,b\n1,2\n')).toThrow(/first row must name the columns/);
  });

  it('exports products in the template columns, so the file imports back unchanged', () => {
    const csv = productsToSheet(
      [{ product_id: '01a16873-0000-7000-8000-000000000020', sku: 'BREAD', name: 'White bread', unit: 'each', unit_price_minor: 120, tax_code: 'VAT15', tax_rate_bp: 1500,
        tax_inclusive: true, active: true, barcodes: ['600'], version: 1, category_id: 'c1', cost_minor: 95, reorder_level_milli: 10000, track_stock: true }],
      [{ id: 'c1', name: 'Bakery', position: 0, active: true, version: 1 }],
    );
    const back = readProductSheet(csv).rows[0]!.row;
    expect(back).toEqual({ name: 'White bread', sku: 'BREAD', barcodes: ['600'], price_minor: 120, cost_minor: 95, category: 'Bakery', unit: 'each', tax_rate_bp: 1500, tax_inclusive: true, track_stock: true, active: true, reorder_level_milli: 10000 });
    expect(readProductSheet(sheetTemplate()).rows).toHaveLength(2);
  });
});

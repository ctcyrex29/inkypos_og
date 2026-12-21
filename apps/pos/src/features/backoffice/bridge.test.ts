import { answerScript, backOfficePath, parseBridgeMessage, safeFilename, sameOrigin } from './bridge';

describe('back office bridge', () => {
  it('reads scan and file requests and ignores anything else', () => {
    expect(parseBridgeMessage(JSON.stringify({ type: 'scan', id: 'n1' }))).toEqual({ type: 'scan', id: 'n1' });
    expect(parseBridgeMessage(JSON.stringify({ type: 'file', id: 'n2', filename: 'Sales report.csv', mimeType: 'text/csv', base64: 'QQ==' }))).toEqual({
      type: 'file', id: 'n2', filename: 'Sales report.csv', mimeType: 'text/csv', base64: 'QQ==',
    });
    expect(parseBridgeMessage('not json')).toBeNull();
    expect(parseBridgeMessage(JSON.stringify({ type: 'delete-everything', id: 'n3' }))).toBeNull();
    expect(parseBridgeMessage(JSON.stringify({ type: 'scan' }))).toBeNull();
  });

  it('keeps file names inside the cache folder', () => {
    expect(safeFilename('../../secrets.db')).toBe('_.._secrets.db');
    expect(safeFilename('..')).toBe('export');
    expect(safeFilename('Stock list – Kwa Mai.pdf')).toBe('Stock list _ Kwa Mai.pdf');
  });

  it('answers the page with a DOM event carrying the request id', () => {
    expect(answerScript({ id: 'n1', code: '600"1' })).toBe(`window.dispatchEvent(new CustomEvent('inkypos:native', { detail: {"id":"n1","code":"600\\"1"} })); true;`);
  });

  it('opens a new product for an unknown barcode, otherwise the dashboard', () => {
    expect(backOfficePath('6001 2')).toBe('/app/products?barcode=6001%202');
    expect(backOfficePath()).toBe('/app');
  });

  it('only treats the back office itself as inside the app', () => {
    const origin = 'https://inkyposog.vercel.app';
    expect(sameOrigin('https://inkyposog.vercel.app/app/stock', origin)).toBe(true);
    expect(sameOrigin('https://wa.me/263714076740', origin)).toBe(false);
    expect(sameOrigin('https://inkyposog.vercel.app.evil.test/', origin)).toBe(false);
    expect(sameOrigin('about:blank', origin)).toBe(true);
  });
});

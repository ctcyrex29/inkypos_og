/**
 * Messages between the back office web page (apps/web, src/lib/native-app.ts)
 * and the till app showing it in a web view. Kept apart from the screen so the
 * parsing can be tested without a web view.
 */

export type BridgeRequest =
  | { type: 'scan'; id: string }
  | { type: 'file'; id: string; filename: string; mimeType: string; base64: string };

/** Reads a message from the page, or null if it is not one the app understands. */
export function parseBridgeMessage(raw: string): BridgeRequest | null {
  let data: unknown;
  try {
    data = JSON.parse(raw);
  } catch {
    return null;
  }
  if (!data || typeof data !== 'object') return null;
  const m = data as Record<string, unknown>;
  if (typeof m.id !== 'string' || m.id.length > 64) return null;
  if (m.type === 'scan') return { type: 'scan', id: m.id };
  if (m.type === 'file' && typeof m.filename === 'string' && typeof m.base64 === 'string') {
    return { type: 'file', id: m.id, filename: safeFilename(m.filename), mimeType: typeof m.mimeType === 'string' ? m.mimeType : 'application/octet-stream', base64: m.base64 };
  }
  return null;
}

/** A file name the page chose, made safe to use as a path in the app's cache folder. */
export function safeFilename(name: string): string {
  const clean = name.replace(/[^\w.\- ]+/g, '_').replace(/^\.+/, '').trim().slice(0, 100);
  return clean || 'export';
}

/** JavaScript that hands an answer back to the page (see NATIVE_EVENT in apps/web). */
export function answerScript(detail: { id: string; code?: string | null; ok?: boolean }): string {
  return `window.dispatchEvent(new CustomEvent('inkypos:native', { detail: ${JSON.stringify(detail)} })); true;`;
}

/** The back office page to open: the dashboard, or a new product for a barcode the till did not know. */
export function backOfficePath(barcode?: string | null): string {
  return barcode ? `/app/products?barcode=${encodeURIComponent(barcode)}` : '/app';
}

/** Whether a link stays inside the back office (others open in the phone's browser). */
export function sameOrigin(url: string, origin: string): boolean {
  if (url.startsWith('about:') || url.startsWith('blob:') || url.startsWith('data:')) return true;
  try {
    return new URL(url).origin === new URL(origin).origin;
  } catch {
    return false;
  }
}

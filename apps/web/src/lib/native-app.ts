/**
 * The back office also runs inside the InkyPOS till app (a manager-only screen
 * that shows this site in a web view). There the page can ask the app to scan
 * a barcode with the phone camera and to save or share exported files, which a
 * web view cannot download by itself.
 *
 * Messages to the app are JSON strings sent with window.ReactNativeWebView.postMessage;
 * answers come back as an "inkypos:native" DOM event with { id, ... } in detail.
 */

interface NativeBridge {
  postMessage: (message: string) => void;
}

declare global {
  interface Window {
    ReactNativeWebView?: NativeBridge;
  }
}

export type NativeAnswer = { id: string; code?: string | null; ok?: boolean };

export const NATIVE_EVENT = 'inkypos:native';

/** True when this page is the back office screen of the InkyPOS app. */
export function insideInkyPosApp(): boolean {
  return typeof window !== 'undefined' && typeof window.ReactNativeWebView?.postMessage === 'function';
}

let nextId = 0;

function ask(message: Record<string, unknown>): Promise<NativeAnswer> {
  const bridge = window.ReactNativeWebView;
  if (!bridge) return Promise.reject(new Error('Only available in the InkyPOS app.'));
  const id = `n${Date.now()}-${nextId++}`;
  return new Promise((resolve) => {
    const onAnswer = (event: Event) => {
      const detail = (event as CustomEvent<NativeAnswer>).detail;
      if (detail?.id !== id) return;
      window.removeEventListener(NATIVE_EVENT, onAnswer);
      resolve(detail);
    };
    window.addEventListener(NATIVE_EVENT, onAnswer);
    bridge.postMessage(JSON.stringify({ ...message, id }));
  });
}

/** Opens the app's camera scanner; the code read, or null when the manager cancelled. */
export async function scanBarcode(): Promise<string | null> {
  const answer = await ask({ type: 'scan' });
  return answer.code ?? null;
}

/** Hands a file to the app, which offers to save or share it. */
export async function shareFile(blob: Blob, filename: string): Promise<void> {
  const base64 = await new Promise<string>((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).replace(/^data:[^,]*,/, ''));
    reader.onerror = () => reject(reader.error ?? new Error('Could not read the file.'));
    reader.readAsDataURL(blob);
  });
  await ask({ type: 'file', filename, mimeType: blob.type || 'application/octet-stream', base64 });
}

/** Adds a scanned code to a comma-separated list of barcodes, once. */
export function addBarcode(list: string, code: string): string {
  const codes = list.split(/[\s,]+/).filter(Boolean);
  const clean = code.trim();
  if (!clean || codes.includes(clean)) return codes.join(', ');
  return [...codes, clean].join(', ');
}

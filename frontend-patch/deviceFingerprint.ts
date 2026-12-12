/**
 * Device fingerprint + lightweight client signals for fraud protection.
 * The fingerprint is a SHA-256 of stable browser/hardware traits (no IP, no personal data). On its own it is NOT unique
 * (identical phone models match); the server only treats it as "same device" when something else matches too.
 * Also mirrors the random device id into IndexedDB so clearing localStorage/cookies does not create a new id.
 */
let cachedFp = '';
const loadedAt = Date.now();
let firstFocusAt = 0;

const hex = (buf: ArrayBuffer) => Array.from(new Uint8Array(buf), (b) => b.toString(16).padStart(2, '0')).join('');

async function compute(): Promise<string> {
  try {
    const parts: string[] = [];
    const n = navigator as any;
    parts.push(String(n.platform || ''), String(n.hardwareConcurrency || ''), String(n.deviceMemory || ''), String(n.maxTouchPoints || 0));
    parts.push((n.languages || [n.language || '']).join(','));
    parts.push(`${screen.width}x${screen.height}x${screen.colorDepth}@${window.devicePixelRatio || 1}`);
    try { parts.push(Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch { parts.push(''); }
    try {
      const c = document.createElement('canvas');
      c.width = 200; c.height = 40;
      const x = c.getContext('2d');
      if (x) {
        x.textBaseline = 'top'; x.font = '14px Arial'; x.fillStyle = '#f60'; x.fillRect(10, 5, 80, 20);
        x.fillStyle = '#069'; x.fillText('nc-fp éকা 1.0', 4, 8);
        parts.push(c.toDataURL().slice(-120));
      }
    } catch { parts.push(''); }
    try {
      const gl = (document.createElement('canvas').getContext('webgl') as WebGLRenderingContext | null);
      const ext = gl?.getExtension('WEBGL_debug_renderer_info');
      parts.push(gl && ext ? `${gl.getParameter(ext.UNMASKED_VENDOR_WEBGL)}|${gl.getParameter(ext.UNMASKED_RENDERER_WEBGL)}` : '');
    } catch { parts.push(''); }
    const data = new TextEncoder().encode(parts.join('||'));
    return hex(await crypto.subtle.digest('SHA-256', data)).slice(0, 48);
  } catch {
    return '';
  }
}

/** Synchronous read of the (already computed) fingerprint; '' until ready or when unavailable. */
export function getFingerprintSync(): string {
  return cachedFp;
}

export async function getFingerprint(): Promise<string> {
  if (!cachedFp) cachedFp = await compute();
  return cachedFp;
}

export function getClientSignals(): { fill_ms: number; tz: string; webdriver: boolean } {
  let tz = '';
  try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch { /* ignore */ }
  const since = firstFocusAt || loadedAt;
  return { fill_ms: Math.max(0, Date.now() - since), tz, webdriver: (navigator as any).webdriver === true };
}

/** Extra order/guard body fields. */
export function deviceExtras(): { device_fp?: string; client_signals: ReturnType<typeof getClientSignals> } {
  const fp = getFingerprintSync();
  return fp ? { device_fp: fp, client_signals: getClientSignals() } : { client_signals: getClientSignals() };
}

// ---- IndexedDB mirror of the device id -------------------------------------------------------------------------------
const IDB_DB = 'nc-dev';
const IDB_STORE = 'kv';
function idb(): Promise<IDBDatabase> {
  return new Promise((res, rej) => {
    const r = indexedDB.open(IDB_DB, 1);
    r.onupgradeneeded = () => r.result.createObjectStore(IDB_STORE);
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
  });
}
async function idbGet(): Promise<string | null> {
  const db = await idb();
  return new Promise((res) => {
    const q = db.transaction(IDB_STORE).objectStore(IDB_STORE).get('device_id');
    q.onsuccess = () => res((q.result as string) || null);
    q.onerror = () => res(null);
  });
}
async function idbSet(v: string): Promise<void> {
  const db = await idb();
  await new Promise<void>((res) => {
    const t = db.transaction(IDB_STORE, 'readwrite');
    t.objectStore(IDB_STORE).put(v, 'device_id');
    t.oncomplete = () => res();
    t.onerror = () => res();
  });
}

/** Call once at startup: restores the device id from IndexedDB if localStorage+cookie were cleared, else mirrors it there. */
export async function initDeviceIdentity(getId: () => string, restore: (id: string) => void): Promise<void> {
  try {
    document.addEventListener('focusin', () => { if (!firstFocusAt) firstFocusAt = Date.now(); }, { once: true, capture: true });
    void getFingerprint();
    const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    let local: string | null = null;
    try { local = localStorage.getItem('mf_device_id'); } catch { /* ignore */ }
    const stored = await idbGet();
    if ((!local || !UUID_RE.test(local)) && stored && UUID_RE.test(stored)) restore(stored);
    await idbSet(getId());
  } catch { /* storage unavailable: fingerprint still works */ }
}

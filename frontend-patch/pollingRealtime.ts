/**
 * Drop-in WebSocket replacement for supabase-js Realtime on a backend that cannot hold WebSockets (cPanel/PHP).
 * Speaks just enough of the Phoenix v2 protocol for `channel().on('postgres_changes', ...)` and answers
 * heartbeat/join/leave locally; changes are fetched by POSTing the active subscriptions to `<api>/realtime/v1/poll`.
 * Only `postgres_changes` is supported (that is all this app uses).
 */
type Frame = [string | null, string | null, string, string, any];
interface Sub { id: number; topic: string; joinRef: string | null; event: string; table: string; filter?: string; since: string | null }

const POLL_MS = 3000;
const SEEN_MAX = 3000;

export class PollingSocket {
  static readonly CONNECTING = 0; static readonly OPEN = 1; static readonly CLOSING = 2; static readonly CLOSED = 3;
  readonly CONNECTING = 0; readonly OPEN = 1; readonly CLOSING = 2; readonly CLOSED = 3;
  readyState = 0;
  binaryType: string = 'arraybuffer';
  bufferedAmount = 0;
  extensions = '';
  protocol = '';
  url: string;
  onopen: ((ev: any) => void) | null = null;
  onmessage: ((ev: { data: string }) => void) | null = null;
  onclose: ((ev: any) => void) | null = null;
  onerror: ((ev: any) => void) | null = null;

  private base: string;
  private apikey: string;
  private token: string | null = null;
  private subs: Sub[] = [];
  private seen: string[] = [];
  private seenSet = new Set<string>();
  private nextId = 1;
  private timer: ReturnType<typeof setInterval> | null = null;
  private busy = false;
  private onVisible = () => { if (typeof document !== 'undefined' && !document.hidden) void this.poll(); };

  constructor(url: string, _protocols?: string | string[]) {
    this.url = url;
    const u = new URL(url);
    this.apikey = u.searchParams.get('apikey') || '';
    this.base = `${u.protocol === 'wss:' ? 'https:' : 'http:'}//${u.host}${u.pathname.replace(/\/websocket\/?$/, '')}`;
    setTimeout(() => {
      if (this.readyState !== 0) return;
      this.readyState = 1;
      this.onopen?.({ type: 'open' });
    }, 0);
    this.timer = setInterval(() => void this.poll(), POLL_MS);
    if (typeof document !== 'undefined') document.addEventListener('visibilitychange', this.onVisible);
  }

  addEventListener(type: string, fn: (ev: any) => void) { (this as any)['on' + type] = fn; }
  removeEventListener(type: string) { (this as any)['on' + type] = null; }

  send(data: string) {
    let f: Frame;
    try { f = JSON.parse(data); } catch { return; }
    const [joinRef, ref, topic, event, payload] = f;
    if (topic === 'phoenix' && event === 'heartbeat') return this.reply(null, ref, topic, {});
    if (event === 'phx_join') {
      if (payload?.access_token) this.token = payload.access_token;
      this.subs = this.subs.filter((s) => s.topic !== topic);
      const wanted: any[] = payload?.config?.postgres_changes ?? [];
      const out = wanted.map((w) => {
        const s: Sub = { id: this.nextId++, topic, joinRef, event: String(w.event || '*'), table: String(w.table || ''), filter: w.filter || undefined, since: null };
        this.subs.push(s);
        return { id: s.id, event: w.event, schema: w.schema, table: w.table, ...(w.filter ? { filter: w.filter } : {}) };
      });
      this.reply(joinRef, ref, topic, { postgres_changes: out });
      void this.poll(); // gives the new subscriptions their starting point right away
      return;
    }
    if (event === 'phx_leave') {
      this.subs = this.subs.filter((s) => s.topic !== topic);
      this.reply(joinRef, ref, topic, {});
      this.emit([joinRef, null, topic, 'phx_close', {}]);
      return;
    }
    if (event === 'access_token') { if (payload?.access_token) this.token = payload.access_token; }
    if (ref) this.reply(joinRef, ref, topic, {});
  }

  close(code = 1000, reason = '') {
    if (this.readyState === 3) return;
    this.readyState = 3;
    if (this.timer) clearInterval(this.timer);
    if (typeof document !== 'undefined') document.removeEventListener('visibilitychange', this.onVisible);
    this.onclose?.({ type: 'close', code, reason, wasClean: true });
  }

  private emit(f: Frame) { if (this.readyState === 1) this.onmessage?.({ data: JSON.stringify(f) }); }
  private reply(joinRef: string | null, ref: string | null, topic: string, response: any) {
    this.emit([joinRef, ref, topic, 'phx_reply', { status: 'ok', response }]);
  }

  private remember(key: string): boolean {
    if (this.seenSet.has(key)) return false;
    this.seenSet.add(key); this.seen.push(key);
    if (this.seen.length > SEEN_MAX) this.seenSet.delete(this.seen.shift() as string);
    return true;
  }

  private async poll() {
    if (this.busy || this.readyState !== 1 || !this.subs.length) return;
    if (typeof document !== 'undefined' && document.hidden) return;
    this.busy = true;
    try {
      const sent = this.subs.slice();
      const res = await fetch(`${this.base}/poll`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', apikey: this.apikey, Authorization: `Bearer ${this.token || this.apikey}` },
        body: JSON.stringify({ subs: sent.map((s) => ({ id: s.id, table: s.table, event: s.event, filter: s.filter, since: s.since })) }),
      });
      if (!res.ok) return;
      const data = await res.json();
      for (const e of data.events ?? []) {
        const s = sent.find((x) => x.id === e.sub);
        if (!s || !this.subs.includes(s)) continue;
        const key = `${s.id}:${e.type}:${e.record?.id}:${e.type === 'UPDATE' ? e.record?.updated_at : e.record?.created_at}`;
        if (!this.remember(key)) continue;
        this.emit([s.joinRef, null, s.topic, 'postgres_changes', {
          ids: [s.id],
          data: { schema: e.schema, table: e.table, commit_timestamp: e.commit_timestamp, type: e.type, columns: [], record: e.record, old_record: e.old_record, errors: null },
        }]);
      }
      for (const s of sent) s.since = data.now;
    } catch { /* offline / server hiccup: try again next tick */ }
    finally { this.busy = false; }
  }
}

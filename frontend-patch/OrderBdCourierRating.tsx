import { RefreshCw, Loader2 } from 'lucide-react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui/button';
import { supabase } from '@/integrations/supabase/client';

type Row = { phone: string; rating: number | null; total_deliveries: number | null; successful_deliveries: number | null; failed_deliveries: number | null; source: string | null; courier_data: Record<string, { success: number; cancel: number; total: number }> | null; expires_at: string | null };

// Courier lookups run one-by-two so opening a long Orders page never floods the BD Courier API.
let chain: Promise<unknown> = Promise.resolve();
const queue = <T,>(fn: () => Promise<T>): Promise<T> => { const p = chain.then(fn, fn); chain = p.catch(() => undefined); return p; };

const num = (v: unknown) => { const n = Number(v); return Number.isFinite(n) ? n : 0; };
/** courier_data may come back as an object keyed by courier, a list, or a JSON string; show only entries we can read. */
const splitText = (raw: unknown): string => {
  let d: unknown = raw;
  if (typeof d === 'string') { try { d = JSON.parse(d); } catch { return ''; } }
  if (!d || typeof d !== 'object') return '';
  const entries: [string, any][] = Array.isArray(d)
    ? (d as any[]).map((v, i) => [String(v?.name ?? v?.courier ?? v?.provider ?? ''), v] as [string, any]).filter(([n], i) => n !== '' || i < 0)
    : Object.entries(d as Record<string, any>);
  return entries.filter(([n, v]) => n && v && typeof v === 'object')
    .map(([n, v]) => `${n}: ${num(v.success ?? v.success_parcel ?? v.delivered)}✓ ${num(v.cancel ?? v.cancelled_parcel ?? v.cancelled)}✕`).join(' · ');
};

const read = async (phone: string): Promise<Row | null> => {
  const { data } = await supabase.from('fraud_check_cache').select('phone, rating, total_deliveries, successful_deliveries, failed_deliveries, source, courier_data, expires_at').eq('phone', phone).maybeSingle();
  return (data as unknown as Row | null) ?? null;
};
const lookup = (phone: string) => queue(async () => { await supabase.functions.invoke('check-courier-history', { body: { phone } }); return read(phone); });

export const useBdCourierRating = (phone: string) => {
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ['bd-courier-rating', phone],
    staleTime: 5 * 60 * 1000,
    enabled: !!phone,
    queryFn: async () => {
      const cached = await read(phone);
      if (cached) return cached;
      try { return await lookup(phone); } catch { return null; }
    },
  });
  const reload = async () => { const r = await lookup(phone); qc.setQueryData(['bd-courier-rating', phone], r); return r; };
  return { ...q, reload };
};

export function OrderBdCourierRating({ phone }: { phone: string }) {
  const { data, isLoading, isFetching, reload } = useBdCourierRating(phone);
  const total = data?.total_deliveries ?? 0;
  const rating = data?.rating ?? null;
  const fresh = !data || data.source === 'new_customer' || total === 0;
  const tone = fresh ? 'text-muted-foreground' : rating != null && rating >= 80 ? 'text-primary' : rating != null && rating >= 60 ? 'text-amber-600' : 'text-destructive';
  const split = splitText(data?.courier_data);
  return <div className="mt-1 flex max-w-[220px] items-center gap-1 text-[10px]" onClick={(e) => e.stopPropagation()}>
    <div className="min-w-0 flex-1 rounded border border-border px-1.5 py-1" title={split || 'BD Courier rating'}>
      <div className="text-[9px] uppercase tracking-wide text-muted-foreground">BD Courier</div>
      {isLoading ? <Loader2 className="h-3 w-3 animate-spin" /> : fresh
        ? <div className="font-semibold text-muted-foreground">No courier history</div>
        : <div className={`flex items-center justify-between gap-2 font-semibold tabular-nums ${tone}`}>
            <span>{data?.successful_deliveries ?? 0} ✓</span><span>{data?.failed_deliveries ?? 0} ✕</span><span>{rating}%</span>
          </div>}
      {split && <div className="truncate text-[9px] text-muted-foreground">{split}</div>}
    </div>
    <Button type="button" variant="ghost" size="icon" className="h-6 w-6 shrink-0" disabled={isFetching}
      onClick={async (e) => { e.stopPropagation(); try { await reload(); } catch { /* shown as no history */ } }} aria-label="Reload BD Courier rating">
      {isFetching ? <Loader2 className="h-3 w-3 animate-spin" /> : <RefreshCw className="h-3 w-3" />}
    </Button>
  </div>;
}

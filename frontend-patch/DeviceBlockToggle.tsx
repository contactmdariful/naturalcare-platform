import { useQuery, useQueryClient } from '@tanstack/react-query';
import { supabase } from '@/integrations/supabase/client';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useToast } from '@/hooks/use-toast';
import { Smartphone, Ban, Unlock, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { showFriendlyErrorToast } from '@/lib/friendlyError';

interface DeviceBlockToggleProps {
  deviceId: string;
  orderNumber?: string;
  customerName?: string;
  customerPhone?: string;
  compact?: boolean;
}

type Kind = 'temporary' | '30days' | 'permanent';

const normPhone = (p?: string) => {
  const d = (p || '').replace(/\D/g, '');
  if (!d) return '';
  if (d.startsWith('880')) return d;
  return '880' + d.replace(/^0/, '');
};

const DeviceBlockToggle = ({ deviceId, orderNumber, customerName, customerPhone, compact = false }: DeviceBlockToggleProps) => {
  const { toast } = useToast();
  const queryClient = useQueryClient();
  const [loading, setLoading] = useState(false);
  const [open, setOpen] = useState(false);
  const [kind, setKind] = useState<Kind>('30days');
  const [hours, setHours] = useState('24');
  const [withFp, setWithFp] = useState(true);
  const [withPhone, setWithPhone] = useState(false);

  const { data: blockedEntry } = useQuery({
    queryKey: ['blocked-entry-check', deviceId],
    queryFn: async () => {
      const { data } = await supabase.from('blocked_entries').select('id, expires_at').eq('type', 'device').eq('value', deviceId).maybeSingle();
      return data as { id: string; expires_at: string | null } | null;
    },
  });
  const { data: fp } = useQuery({
    queryKey: ['device-fp-of', deviceId],
    queryFn: async () => {
      const { data } = await supabase.from('orders').select('device_fp').eq('device_id', deviceId).not('device_fp', 'is', null).order('created_at', { ascending: false }).limit(1);
      return ((data as any[])?.[0]?.device_fp as string | undefined) || null;
    },
  });

  const expired = !!blockedEntry?.expires_at && new Date(blockedEntry.expires_at).getTime() < Date.now();
  const isBlocked = !!blockedEntry && !expired;
  const phoneVal = normPhone(customerPhone);

  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['blocked-entry-check', deviceId] });
    queryClient.invalidateQueries({ queryKey: ['blocked-entries'] });
  };

  const unblock = async () => {
    setLoading(true);
    try {
      const { error } = await supabase.from('blocked_entries').delete().eq('type', 'device').eq('value', deviceId);
      if (error) throw error;
      if (fp) await supabase.from('blocked_entries').delete().eq('type', 'device').eq('value', `fp:${fp}`);
      toast({ title: 'Device unblocked', description: 'This device can now place orders again.' });
      refresh();
    } catch (err: any) {
      showFriendlyErrorToast(toast, err, 'blocking');
    } finally {
      setLoading(false);
    }
  };

  const doBlock = async () => {
    setLoading(true);
    try {
      let expires_at: string | null = null;
      let label = 'Permanent';
      if (kind === '30days') {
        expires_at = new Date(Date.now() + 30 * 86400000).toISOString();
        label = '30 days';
      } else if (kind === 'temporary') {
        const h = Math.max(1, Math.min(24 * 365, Number(hours) || 24));
        expires_at = new Date(Date.now() + h * 3600000).toISOString();
        label = `Temporary (${h}h)`;
      }
      const reason = `${label} block — ${orderNumber ? `order ${orderNumber}` : customerName ? `customer ${customerName} (${customerPhone})` : 'manual'}`;
      const targets: { type: string; value: string }[] = [{ type: 'device', value: deviceId }];
      if (withFp && fp) targets.push({ type: 'device', value: `fp:${fp}` });
      if (withPhone && phoneVal) targets.push({ type: 'phone', value: phoneVal });
      for (const t of targets) {
        await supabase.from('blocked_entries').delete().eq('type', t.type).eq('value', t.value);
        const { error } = await supabase.from('blocked_entries').insert([{ ...t, reason, expires_at }]);
        if (error) throw error;
      }
      toast({ title: 'Blocked', description: `${label} block applied (${targets.length} item${targets.length > 1 ? 's' : ''}).` });
      setOpen(false);
      refresh();
    } catch (err: any) {
      showFriendlyErrorToast(toast, err, 'blocking');
    } finally {
      setLoading(false);
    }
  };

  const btn = (
    <Button
      variant="ghost"
      size="sm"
      className={`h-6 px-2 text-xs ${isBlocked ? 'text-emerald-600 hover:text-emerald-700' : 'text-destructive hover:text-destructive'}`}
      onClick={() => (isBlocked ? unblock() : setOpen(true))}
      disabled={loading}
    >
      {loading ? <Loader2 className="h-3 w-3 animate-spin" /> : isBlocked ? <><Unlock className="h-3 w-3 mr-1" />Unblock</> : <><Ban className="h-3 w-3 mr-1" />Block</>}
    </Button>
  );
  const badge = isBlocked && (
    <Badge variant="destructive" className="text-[10px] px-1.5 py-0">
      {blockedEntry?.expires_at ? `Blocked till ${new Date(blockedEntry.expires_at).toLocaleDateString()}` : 'Blocked'}
    </Badge>
  );

  const dialog = (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogContent className="max-w-sm">
        <DialogHeader>
          <DialogTitle>কোন ধরনের ব্লক?</DialogTitle>
          <DialogDescription>ব্লক শেষ হলে (Temporary/৩০ দিন) কাস্টমার নিজে থেকেই আবার অর্ডার করতে পারবে।</DialogDescription>
        </DialogHeader>
        <RadioGroup value={kind} onValueChange={(v) => setKind(v as Kind)} className="space-y-2">
          <div className="flex items-center gap-2"><RadioGroupItem value="temporary" id="bk-t" /><Label htmlFor="bk-t">Temporary (সন্দেহজনক)</Label>
            {kind === 'temporary' && <><Input className="h-7 w-16" type="number" min={1} value={hours} onChange={(e) => setHours(e.target.value)} /><span className="text-xs">ঘণ্টা</span></>}
          </div>
          <div className="flex items-center gap-2"><RadioGroupItem value="30days" id="bk-30" /><Label htmlFor="bk-30">৩০ দিন</Label></div>
          <div className="flex items-center gap-2"><RadioGroupItem value="permanent" id="bk-p" /><Label htmlFor="bk-p">Permanent (ফেক / বারবার সমস্যা)</Label></div>
        </RadioGroup>
        <div className="space-y-2 pt-1">
          <div className="flex items-center gap-2"><Checkbox id="bk-fp" checked={withFp && !!fp} disabled={!fp} onCheckedChange={(v) => setWithFp(!!v)} /><Label htmlFor="bk-fp" className="text-xs">ডিভাইস ফিঙ্গারপ্রিন্টও ব্লক {fp ? '' : '(এই অর্ডারে নেই)'}</Label></div>
          {phoneVal && <div className="flex items-center gap-2"><Checkbox id="bk-ph" checked={withPhone} onCheckedChange={(v) => setWithPhone(!!v)} /><Label htmlFor="bk-ph" className="text-xs">ফোন নম্বরও ব্লক ({customerPhone})</Label></div>}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => setOpen(false)}>Cancel</Button>
          <Button variant="destructive" onClick={doBlock} disabled={loading}>{loading && <Loader2 className="h-3 w-3 animate-spin mr-1" />}Block</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );

  if (compact) {
    return (
      <div className="flex items-center gap-2 text-xs">
        <span className="font-mono truncate flex-1" title={deviceId}>{deviceId.substring(0, 12)}...</span>
        {badge}{btn}{dialog}
      </div>
    );
  }
  return (
    <div className="flex items-center gap-2 mt-2">
      <Smartphone className="h-4 w-4 text-muted-foreground" />
      <span className="text-xs font-mono text-muted-foreground truncate max-w-[200px]">{deviceId}</span>
      {badge}{btn}{dialog}
    </div>
  );
};

export default DeviceBlockToggle;

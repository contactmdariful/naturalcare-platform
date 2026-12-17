import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

const REASONS = ['Customer নিতে চায় না', 'ভুয়া / Fake', 'ফোন বন্ধ / ধরছে না', 'Duplicate (অর্ডার আছে)', 'অন্য কারণ'];

/** Direct "Cancel" for incomplete orders (works on phones): pick a reason, confirm. The lead moves to the Cancelled tab; nothing is deleted. */
export default function IncompleteCancelDialog({ count, busy, onConfirm, onClose }: {
  count: number; busy?: boolean; onConfirm: (reason: string) => void; onClose: () => void;
}) {
  const [reason, setReason] = useState<string>(REASONS[0]);
  const [other, setOther] = useState('');
  const finalReason = reason === 'অন্য কারণ' && other.trim() ? other.trim() : reason;
  return (
    <Dialog open={count > 0} onOpenChange={(o) => { if (!o) onClose(); }}>
      <DialogContent className="max-w-sm">
        <DialogHeader>
          <DialogTitle>Cancel {count > 1 ? `${count} incomplete orders` : 'this incomplete order'}?</DialogTitle>
          <DialogDescription>কারণ বেছে নিন। এটি Cancelled ট্যাবে চলে যাবে, কিছু ডিলিট হবে না।</DialogDescription>
        </DialogHeader>
        <div className="flex flex-wrap gap-2">
          {REASONS.map((r) => (
            <button key={r} type="button" onClick={() => setReason(r)}
              className={cn('rounded-full border px-3 py-1.5 text-xs font-medium', reason === r ? 'border-destructive bg-destructive/10 text-destructive' : 'border-border text-foreground')}>
              {r}
            </button>
          ))}
        </div>
        {reason === 'অন্য কারণ' && <Input value={other} onChange={(e) => setOther(e.target.value)} placeholder="কারণ লিখুন (ঐচ্ছিক)" maxLength={120} />}
        <DialogFooter className="gap-2 sm:gap-2">
          <Button variant="outline" onClick={onClose} disabled={busy}>Back</Button>
          <Button variant="destructive" onClick={() => onConfirm(finalReason)} disabled={busy}>{busy ? 'Cancelling…' : 'Cancel order'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

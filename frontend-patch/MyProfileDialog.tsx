import { useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Camera, Loader2 } from 'lucide-react';
import { supabase } from '@/integrations/supabase/client';
import { useAuth } from '@/contexts/authContextCore';
import { toast } from 'sonner';

export interface MyProfile { email: string; display_name: string | null; phone: string | null; avatar_url: string | null }

async function call(body: Record<string, unknown>) {
  const { data, error } = await supabase.functions.invoke('my-profile', { body });
  if (error) {
    let msg = 'Something went wrong. Please try again.';
    try { const j = await (error as any).context?.json?.(); if (j?.error) msg = j.error; } catch { /* keep default */ }
    throw new Error(msg);
  }
  if ((data as any)?.error) throw new Error((data as any).error);
  return data as { success: boolean; profile?: MyProfile };
}

export const useMyProfile = (enabled = true) => {
  const { user } = useAuth();
  return useQuery({
    queryKey: ['my-profile', user?.id],
    enabled: enabled && !!user?.id,
    staleTime: 5 * 60_000,
    queryFn: async () => (await call({ action: 'get' })).profile as MyProfile,
  });
};

const MyProfileDialog = ({ open, onOpenChange }: { open: boolean; onOpenChange: (o: boolean) => void }) => {
  const { user } = useAuth();
  const qc = useQueryClient();
  const { data: profile } = useMyProfile(open);
  const [name, setName] = useState<string | null>(null);
  const [phone, setPhone] = useState<string | null>(null);
  const [curPw, setCurPw] = useState('');
  const [newPw, setNewPw] = useState('');
  const [newPw2, setNewPw2] = useState('');
  const [newEmail, setNewEmail] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);

  const nameVal = name ?? profile?.display_name ?? '';
  const phoneVal = phone ?? profile?.phone ?? '';
  const refresh = (p?: MyProfile) => { if (p) qc.setQueryData(['my-profile', user?.id], p); else qc.invalidateQueries({ queryKey: ['my-profile'] }); };
  const run = async (key: string, fn: () => Promise<void>) => {
    setBusy(key);
    try { await fn(); } catch (e: any) { toast.error(e?.message || 'Failed'); } finally { setBusy(null); }
  };

  const saveBasics = () => run('basics', async () => {
    const r = await call({ action: 'update_profile', display_name: nameVal, phone: phoneVal });
    refresh(r.profile); setName(null); setPhone(null); toast.success('Profile saved');
  });

  const onPicture = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file || !user) return;
    if (!file.type.startsWith('image/')) { toast.error('Please select an image file'); return; }
    if (file.size > 3 * 1024 * 1024) { toast.error('Picture must be under 3 MB'); return; }
    run('avatar', async () => {
      const ext = (file.name.split('.').pop() || 'jpg').toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 5) || 'jpg';
      const path = `${user.id}/avatar.${ext}`;
      const up = await supabase.storage.from('team-avatars').upload(path, file, { upsert: true });
      if (up.error) throw up.error;
      const signed = await supabase.storage.from('team-avatars').createSignedUrl(path, 60 * 60 * 24 * 365 * 10);
      if (signed.error || !signed.data?.signedUrl) throw signed.error || new Error('Could not create picture link');
      const r = await call({ action: 'update_profile', avatar_url: signed.data.signedUrl });
      refresh(r.profile); toast.success('Picture updated');
    });
  };

  const changePw = () => run('pw', async () => {
    if (newPw.length < 6) throw new Error('New password must be at least 6 characters');
    if (newPw !== newPw2) throw new Error('New passwords do not match');
    await call({ action: 'change_password', current_password: curPw, new_password: newPw });
    setCurPw(''); setNewPw(''); setNewPw2('');
    toast.success('Password changed. Other devices were signed out.');
  });

  const changeEmail = () => run('email', async () => {
    const r = await call({ action: 'change_email', current_password: curPw, new_email: newEmail });
    refresh(r.profile); setCurPw(''); setNewEmail('');
    toast.success('Email changed. Use the new email next time you sign in.');
  });

  const shown = profile?.display_name || user?.email || 'U';
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>My profile</DialogTitle></DialogHeader>
        <div className="flex items-center gap-4">
          <div className="relative">
            <Avatar className="h-16 w-16">
              {profile?.avatar_url && <AvatarImage src={profile.avatar_url} alt="" />}
              <AvatarFallback className="bg-primary text-primary-foreground text-lg">{shown.slice(0, 2).toUpperCase()}</AvatarFallback>
            </Avatar>
            <Button type="button" size="icon" variant="secondary" className="absolute -bottom-1 -right-1 h-7 w-7 rounded-full" onClick={() => fileRef.current?.click()} disabled={busy === 'avatar'} aria-label="Change picture">
              {busy === 'avatar' ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Camera className="h-3.5 w-3.5" />}
            </Button>
            <input ref={fileRef} type="file" accept="image/*" className="hidden" onChange={onPicture} />
          </div>
          <div className="min-w-0">
            <p className="truncate font-medium">{profile?.display_name || 'No name yet'}</p>
            <p className="truncate text-xs text-muted-foreground">{profile?.email || user?.email}</p>
          </div>
        </div>
        <Tabs defaultValue="info">
          <TabsList className="grid w-full grid-cols-3">
            <TabsTrigger value="info">Details</TabsTrigger>
            <TabsTrigger value="password">Password</TabsTrigger>
            <TabsTrigger value="email">Email</TabsTrigger>
          </TabsList>
          <TabsContent value="info" className="space-y-3 pt-2">
            <div className="space-y-1.5"><Label htmlFor="mp-name">Name</Label><Input id="mp-name" value={nameVal} maxLength={80} onChange={(e) => setName(e.target.value)} /></div>
            <div className="space-y-1.5"><Label htmlFor="mp-phone">Phone</Label><Input id="mp-phone" value={phoneVal} maxLength={30} inputMode="tel" onChange={(e) => setPhone(e.target.value)} /></div>
            <p className="text-xs text-muted-foreground">This name appears on order locks, notes and history.</p>
            <Button className="w-full" onClick={saveBasics} disabled={busy === 'basics' || !nameVal.trim()}>{busy === 'basics' && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Save</Button>
          </TabsContent>
          <TabsContent value="password" className="space-y-3 pt-2">
            <div className="space-y-1.5"><Label htmlFor="mp-cur">Current password</Label><Input id="mp-cur" type="password" autoComplete="current-password" value={curPw} onChange={(e) => setCurPw(e.target.value)} /></div>
            <div className="space-y-1.5"><Label htmlFor="mp-new">New password</Label><Input id="mp-new" type="password" autoComplete="new-password" value={newPw} onChange={(e) => setNewPw(e.target.value)} /></div>
            <div className="space-y-1.5"><Label htmlFor="mp-new2">Repeat new password</Label><Input id="mp-new2" type="password" autoComplete="new-password" value={newPw2} onChange={(e) => setNewPw2(e.target.value)} /></div>
            <Button className="w-full" onClick={changePw} disabled={busy === 'pw' || !curPw || !newPw}>{busy === 'pw' && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Change password</Button>
            <p className="text-xs text-muted-foreground">Forgot it? Sign out and use "Forgot password" on the login page.</p>
          </TabsContent>
          <TabsContent value="email" className="space-y-3 pt-2">
            <div className="space-y-1.5"><Label htmlFor="mp-mail">New email</Label><Input id="mp-mail" type="email" autoComplete="email" value={newEmail} onChange={(e) => setNewEmail(e.target.value)} /></div>
            <div className="space-y-1.5"><Label htmlFor="mp-cur2">Current password</Label><Input id="mp-cur2" type="password" autoComplete="current-password" value={curPw} onChange={(e) => setCurPw(e.target.value)} /></div>
            <Button className="w-full" onClick={changeEmail} disabled={busy === 'email' || !curPw || !newEmail}>{busy === 'email' && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Change email</Button>
          </TabsContent>
        </Tabs>
      </DialogContent>
    </Dialog>
  );
};

export default MyProfileDialog;

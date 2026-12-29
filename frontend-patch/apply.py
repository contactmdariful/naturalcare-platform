#!/usr/bin/env python3
"""Points the (otherwise unchanged) frontend at the Laravel backend served from the site's own /api.
Usage: apply.py <frontend-src-dir>. Idempotent. Touches exactly: client.ts (+ backendFetch.ts), backendConfig.ts, abandonedCheckoutDraft.ts, index.html preconnect (+ adds pollingRealtime.ts)."""
import pathlib, shutil, sys

root = pathlib.Path(sys.argv[1])
here = pathlib.Path(__file__).parent
URL_EXPR = "(typeof window !== 'undefined' ? window.location.origin : 'https://naturalcareltd.com') + '/api'"

def edit(rel, pairs):
    p = root / rel
    s = p.read_text()
    for old, new in pairs:
        if new and new in s:
            continue
        if not new and old not in s:
            continue
        if old not in s:
            sys.exit(f"{rel}: expected text not found: {old[:60]}")
        s = s.replace(old, new, 1)
    p.write_text(s)

shutil.copy(here / 'pollingRealtime.ts', root / 'src/integrations/supabase/pollingRealtime.ts')
shutil.copy(here / 'backendFetch.ts', root / 'src/integrations/supabase/backendFetch.ts')

if 'global: { fetch: backendFetch }' not in (root / 'src/integrations/supabase/client.ts').read_text():
  edit('src/integrations/supabase/client.ts', [
      ('const SUPABASE_URL = "https://jwudzxastqtmigrymovr.supabase.co";', f"const SUPABASE_URL = {URL_EXPR};"),
      ("import { brokeredPreviewStorage } from './previewAuthStorage';", "import { brokeredPreviewStorage } from './previewAuthStorage';\nimport { PollingSocket } from './pollingRealtime';"),
      ("    autoRefreshToken: true,\n  }\n});", "    autoRefreshToken: true,\n  },\n  realtime: { transport: PollingSocket as any },\n});"),
      ("import { PollingSocket } from './pollingRealtime';", "import { PollingSocket } from './pollingRealtime';\nimport { backendFetch } from './backendFetch';"),
      ("  realtime: { transport: PollingSocket as any },\n});", "  realtime: { transport: PollingSocket as any },\n  global: { fetch: backendFetch },\n});"),
  ])
edit('src/lib/backendConfig.ts', [
    ("export const BACKEND_URL = 'https://jwudzxastqtmigrymovr.supabase.co';", f"export const BACKEND_URL = {URL_EXPR};"),
])
edit('src/lib/abandonedCheckoutDraft.ts', [
    ("const url = `https://${projectRef}.supabase.co/functions/v1/abandoned-checkout`;", "const url = `${BACKEND_URL}/functions/v1/abandoned-checkout`;"),
])
edit('index.html', [('    <link rel="preconnect" href="https://jwudzxastqtmigrymovr.supabase.co" />\n', '')])

# Tracking chunks are optional: if an ad-blocker/extension/network blocks one, the storefront must keep working (originally the whole app went blank).
edit('src/components/common/DeferredTracking.tsx', [
    ("import { lazy, Suspense, useEffect, useState } from 'react';",
     "import { lazy as reactLazy, Component, Suspense, useEffect, useState, type ComponentType, type ReactNode } from 'react';\n"
     "const lazy = <T extends ComponentType<any>>(load: () => Promise<{ default: T }>) =>\n"
     "  reactLazy(() => load().catch(() => ({ default: (() => null) as unknown as T })));\n"
     "class TrackingBoundary extends Component<{ children: ReactNode }, { failed: boolean }> {\n"
     "  state = { failed: false };\n"
     "  static getDerivedStateFromError() { return { failed: true }; }\n"
     "  componentDidCatch() {}\n"
     "  render() { return this.state.failed ? null : this.props.children; }\n"
     "}"),
    ("    <Suspense fallback={null}>\n      <MetaTrackingInit />", "    <TrackingBoundary><Suspense fallback={null}>\n      <MetaTrackingInit />"),
    ("      <EngagementTracker />\n    </Suspense>", "      <EngagementTracker />\n    </Suspense></TrackingBoundary>"),
])

# Neutral file names: ad-blockers filter by URL words (pixel, gtm, tiktok, analytics, tracking...). Several storefront-critical chunks
# were named after tracking modules, so a filter hit blanked the page. Hash-only names cannot match any word-based rule.
edit('vite.config.ts', [
    ("      output: {\n        manualChunks: {",
     "      output: {\n        entryFileNames: 'assets/[hash].js',\n        chunkFileNames: 'assets/[hash].js',\n        manualChunks: {"),
])

# Self-service "My profile" for every staff member (name, phone, picture, password, email) opened from the admin user menu.
shutil.copy(here / 'MyProfileDialog.tsx', root / 'src/components/admin/MyProfileDialog.tsx')
edit('src/components/admin/AdminLayout.tsx', [
    ("import { Link, NavLink } from 'react-router-dom';",
     "import { Link, NavLink } from 'react-router-dom';\nimport { AvatarImage } from '@/components/ui/avatar';\nimport { useMyProfile } from './MyProfileDialog';\nconst MyProfileDialog = lazy(() => import('./MyProfileDialog'));"),
    ("  const { theme } = useAdminTheme();\n", "  const { theme } = useAdminTheme();\n  const [profileOpen, setProfileOpen] = useState(false);\n  const { data: myProfile } = useMyProfile();\n"),
    ("  const userInitials = user?.email?.slice(0, 2).toUpperCase() || 'AD';",
     "  const userInitials = (myProfile?.display_name || user?.email)?.slice(0, 2).toUpperCase() || 'AD';"),
    ("                      <Avatar className=\"h-7 w-7\">\n                        <AvatarFallback className=\"bg-primary text-primary-foreground text-[10px] font-medium\">\n                          {userInitials}",
     "                      <Avatar className=\"h-7 w-7\">\n                        {myProfile?.avatar_url && <AvatarImage src={myProfile.avatar_url} alt=\"\" />}\n                        <AvatarFallback className=\"bg-primary text-primary-foreground text-[10px] font-medium\">\n                          {userInitials}"),
    ("                        {user?.email?.split('@')[0]}\n                      </span>", "                        {myProfile?.display_name || user?.email?.split('@')[0]}\n                      </span>"),
    ("                    <DropdownMenuItem asChild>\n                      <Link to=\"/admin/settings\">Settings</Link>",
     "                    <DropdownMenuItem onSelect={() => setProfileOpen(true)}>My profile</DropdownMenuItem>\n                    <DropdownMenuItem asChild>\n                      <Link to=\"/admin/settings\">Settings</Link>"),
    ("            <main className=\"flex-1 min-w-0 p-4 md:p-5 lg:p-7 overflow-x-hidden bg-background\">",
     "            {profileOpen && <Suspense fallback={null}><MyProfileDialog open={profileOpen} onOpenChange={setProfileOpen} /></Suspense>}\n            <main className=\"flex-1 min-w-0 p-4 md:p-5 lg:p-7 overflow-x-hidden bg-background\">"),
])
print('patched', root)

# ---- fraud protection: device fingerprint + client signals + server-driven OTP -------------------------------------------
shutil.copy(here / 'deviceFingerprint.ts', root / 'src/lib/deviceFingerprint.ts')
def add_import(rel, after_marker):
    p = root / rel
    s = p.read_text()
    line = "import { deviceExtras } from '@/lib/deviceFingerprint';\n"
    if line not in s:
        if after_marker not in s:
            sys.exit(f"{rel}: import anchor missing")
        s = s.replace(after_marker, after_marker + "\n" + line.rstrip("\n"), 1)
        p.write_text(s)

for rel, anchor in [
    ('src/components/landing/InlineCheckoutSection.tsx', "import OtpVerificationModal from '@/components/checkout/OtpVerificationModal';"),
    ('src/pages/funnel/VideoFunnelCheckout.tsx', "import OtpVerificationModal from '@/components/checkout/OtpVerificationModal';"),
    ('src/pages/spin/SpinFunnelPage.tsx', "import OtpVerificationModal from '@/components/checkout/OtpVerificationModal';"),
]:
    add_import(rel, anchor)
edit('src/components/landing/InlineCheckoutSection.tsx', [
    ("            device_id: getDeviceId(),\n            attribution: { ...captureAttribution(), variant_id", "            device_id: getDeviceId(), ...deviceExtras(),\n            attribution: { ...captureAttribution(), variant_id"),
    ("        if (code === 'BLOCKED') {\n          setLimitModal({ open: true, type: 'CUSTOMER_BLOCKED', message: merged.error });",
     "        if (code === 'OTP_REQUIRED') {\n          setPendingSubmit(data);\n          setOtpModalOpen(true);\n          setIsSubmitting(false);\n          return;\n        }\n        if (code === 'BLOCKED') {\n          setLimitModal({ open: true, type: 'CUSTOMER_BLOCKED', message: merged.error });"),
])
edit('src/pages/spin/SpinFunnelPage.tsx', [("device_id:device,name:form.name.trim()", "device_id:device,...deviceExtras(),name:form.name.trim()")])
edit('src/pages/funnel/VideoFunnelCheckout.tsx', [("          device_id: getDeviceId(),", "          device_id: getDeviceId(), ...deviceExtras(),")])
edit('src/hooks/useCheckoutGuard.ts', [("            device_id: getDeviceId(),", "            device_id: getDeviceId(), ...deviceExtras(),")])
add_import('src/hooks/useCheckoutGuard.ts', "import { getDeviceId } from '@/lib/deviceId';")
edit('src/lib/fraudCheck.ts', [("        device_id: getDeviceId(),\n      },", "        device_id: getDeviceId(), ...deviceExtras(),\n      },")])
add_import('src/lib/fraudCheck.ts', "import { getDeviceId } from '@/lib/deviceId';")
_m = (root / 'src/main.tsx').read_text()
if 'initDeviceIdentity' not in _m:
    _m = _m.replace('import "./index.css";', 'import "./index.css";\nimport { initDeviceIdentity } from "./lib/deviceFingerprint";\nimport { getDeviceId } from "./lib/deviceId";', 1)
    _m += """
setTimeout(() => {
  void initDeviceIdentity(getDeviceId, (id) => {
    try { localStorage.setItem("mf_device_id", id); } catch { /* ignore */ }
  });
}, 800);
"""
    (root / 'src/main.tsx').write_text(_m)
shutil.copy(here / 'DeviceBlockToggle.tsx', root / 'src/components/admin/DeviceBlockToggle.tsx')
edit('src/pages/admin/BlockedEntries.tsx', [
    ("  reason: string | null;\n  created_at: string;\n};", "  reason: string | null;\n  created_at: string;\n  expires_at?: string | null;\n};"),
    ("                    {entry.reason || '—'}\n", "                    {entry.reason || '—'}{entry.expires_at ? ` · till ${format(new Date(entry.expires_at), 'dd MMM yyyy')}` : ' · permanent'}\n"),
])

# ---- video players: attention animation (zoom + ripple + tapping hand) on every landing-page player -------------------
(root / 'src/styles').mkdir(exist_ok=True)
shutil.copy(here / 'tapHint.css', root / 'src/styles/tapHint.css')
shutil.copy(here / 'TapHint.tsx', root / 'src/components/common/TapHint.tsx')
shutil.copy(here / 'LandingVideoPlayer.tsx', root / 'src/components/landing/LandingVideoPlayer.tsx')
_h = root / 'src/components/landing/HeroSection.tsx'
_t = _h.read_text()
if 'TapHint' not in _t:
    _t = _t.replace("import { handleTrackedCallClick }", "import TapHint from '@/components/common/TapHint';\nimport '@/styles/tapHint.css';\nimport { handleTrackedCallClick }", 1)
    _t = _t.replace('className="w-20 h-20 rounded-full grid place-items-center text-[hsl(var(--accent-foreground))]', 'className="vtap-btn w-20 h-20 rounded-full grid place-items-center text-[hsl(var(--accent-foreground))]')
    _t = _t.replace('<Play className="w-9 h-9 ml-1" fill="currentColor" />\n                            </span>', '<Play className="w-9 h-9 ml-1" fill="currentColor" /><TapHint />\n                            </span>')
    _t = _t.replace('<Play className="w-9 h-9 ml-1" fill="currentColor" />\n                          </span>', '<Play className="w-9 h-9 ml-1" fill="currentColor" /><TapHint />\n                          </span>')
    _t = _t.replace('<Play className="w-9 h-9 ml-1" fill="currentColor" />\n                      </span>', '<Play className="w-9 h-9 ml-1" fill="currentColor" /><TapHint />\n                      </span>')
    _h.write_text(_t)

# ---- admin: WhatsApp settings must be saveable (switch off) even when the saved number is international / invalid ----
edit('src/components/admin/settings/WhatsAppSettings.tsx', [
    ("    (intlNumber.length === 13 && intlNumber.startsWith('880'));", "    (intlNumber.length >= 10 && intlNumber.length <= 15);"),
    ("  const liveWaActive = enabled && isValidNumber && intlNumber.length === 13;", "  const liveWaActive = enabled && isValidNumber && intlNumber.length >= 10;"),
    ("    if (!isValidNumber) {\n      toast.error('Enter a valid Bangladeshi number (e.g. 01917646269 or 8801917646269)');", "    if (!isValidNumber && enabled) {\n      toast.error('Enter a valid WhatsApp number (e.g. 01917646269 or an international number)');"),
    ("disabled={isSaving || !isValidNumber || !isValidDelay}", "disabled={isSaving || (!isValidNumber && enabled) || !isValidDelay}"),
])

# ---- Orders list: BD Courier rating (from the courier API via check-courier-history, cached 6h in fraud_check_cache) ----
shutil.copy(here / 'OrderBdCourierRating.tsx', root / 'src/components/admin/orders/OrderBdCourierRating.tsx')
edit('src/pages/admin/Orders.tsx', [
    ("import { CustomerDeliveryPerformanceDetails, OrderRatingsBlock } from '@/components/admin/orders/OrderRatingsBlock';", "import { CustomerDeliveryPerformanceDetails, OrderRatingsBlock } from '@/components/admin/orders/OrderRatingsBlock';\nimport { OrderBdCourierRating } from '@/components/admin/orders/OrderBdCourierRating';"),
    ("                          onDetails={() => setRatingDetailPhone(order.customer_phone)}\n                        />", "                          onDetails={() => setRatingDetailPhone(order.customer_phone)}\n                        />\n                        <OrderBdCourierRating phone={order.customer_phone} />"),
])
edit('src/components/admin/CustomerCourierRating.tsx', [
    ("import { CustomerDeliveryPerformanceDetails } from './orders/OrderRatingsBlock';", "import { CustomerDeliveryPerformanceDetails } from './orders/OrderRatingsBlock';\nimport { OrderBdCourierRating } from './orders/OrderBdCourierRating';"),
    ("    <h3 className=\"mb-3 text-sm font-semibold text-foreground\">Customer Delivery Performance</h3>", "    <h3 className=\"mb-3 text-sm font-semibold text-foreground\">Customer Delivery Performance</h3>\n    <div className=\"mb-3\"><OrderBdCourierRating phone={phone} expanded /></div>"),
])

# ---- admin navigation: every Settings destination in the sidebars (mobile list was missing 6) and visible chips on phones ----
import re as _re
for _rel in ('src/components/admin/MobileAdminSidebar.tsx', 'src/components/admin/AdminSidebar.tsx'):
    _p = root / _rel
    _s = _p.read_text()
    if 'SETTINGS_NAV.map' not in _s:
        _s2 = _re.sub(r"const settingsSubItems = \[.*?\n\];", "const settingsSubItems = SETTINGS_NAV.map(({ title, url, icon }) => ({ title, url, icon }));", _s, count=1, flags=_re.S)
        if _s2 == _s:
            sys.exit(f"{_rel}: settingsSubItems array not found")
        _s2 = "import { SETTINGS_NAV } from '@/lib/adminSettingsNav';\n" + _s2
        _p.write_text(_s2)
edit('src/pages/admin/Settings.tsx', [
    ('className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 lg:hidden [scrollbar-width:none]"', 'className="-mx-1 flex flex-wrap gap-2 px-1 pb-1 lg:hidden"'),
    ('className={cn(\'flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium\'', 'className={cn(\'flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium\''),
])

# friendlier empty state for the store-history block (it is not the BD Courier rating)
edit('src/components/admin/orders/OrderRatingsBlock.tsx', [
    ('<p className="text-muted-foreground">Data unavailable</p>;\n  return <div className="space-y-1">', '<p className="text-muted-foreground">Store history: no delivered/cancelled orders yet</p>;\n  return <div className="space-y-1">'),
])

# store-history block removed: only the courier (BD Courier) rating is shown
_o = root / 'src/pages/admin/Orders.tsx'
_t = _o.read_text()
_blk = _re.search(r"[ \t]*<OrderRatingsBlock\b.*?/>\n", _t, _re.S)
if _blk:
    _o.write_text(_t.replace(_blk.group(0), "", 1))
edit('src/components/admin/CustomerCourierRating.tsx', [
    ("<h3 className=\"mb-3 text-sm font-semibold text-foreground\">Customer Delivery Performance</h3>", "<h3 className=\"mb-3 text-sm font-semibold text-foreground\">Customer Courier Rating</h3>"),
])
_c = root / 'src/components/admin/CustomerCourierRating.tsx'
_ct = _c.read_text()
_ct = _re.sub(r"\s*<CustomerDeliveryPerformanceDetails phone=\{phone\} />", "", _ct)
_ct = _ct.replace("import { CustomerDeliveryPerformanceDetails } from './orders/OrderRatingsBlock';\n", "")
_c.write_text(_ct)

# ---- Incomplete orders: direct Cancel (mobile cards, desktop row + menu, bulk) with a reason; Orders list shows District · Thana ----
shutil.copy(here / 'IncompleteCancelDialog.tsx', root / 'src/components/admin/IncompleteCancelDialog.tsx')
edit('src/components/admin/IncompleteOrdersPanel.tsx', [
    ("import IncompleteLeadDrawer from './IncompleteLeadDrawer';", "import IncompleteLeadDrawer from './IncompleteLeadDrawer';\nimport IncompleteCancelDialog from './IncompleteCancelDialog';\nimport { useAddRecoveryNote as useAddCancelNote } from '@/hooks/useAbandonedCheckouts';"),
    ("  const updateStatus = useUpdateAbandonedAdminStatus();\n", "  const updateStatus = useUpdateAbandonedAdminStatus();\n  const addCancelNote = useAddCancelNote();\n  const [cancelIds, setCancelIds] = useState<string[]>([]);\n  const [cancelBusy, setCancelBusy] = useState(false);\n"),
    ("  const selectedCount = selected.size;\n", """  const runCancel = async (reason: string) => {
    setCancelBusy(true);
    try {
      for (const id of cancelIds) {
        await updateStatus.mutateAsync({ id, admin_status: 'ignored' });
        await addCancelNote.mutateAsync({ id, note: `Cancelled: ${reason}` });
      }
      toast.success(cancelIds.length > 1 ? `${cancelIds.length} orders cancelled` : 'Order cancelled');
      setCancelIds([]);
      clearSelection();
    } catch (e: any) {
      toast.error(e?.message || 'Cancel failed');
    } finally {
      setCancelBusy(false);
    }
  };

  const selectedCount = selected.size;
"""),
    ("['ignored','Ignored']", "['ignored','Cancelled']"),
    ("""                  <Button size="sm" variant="outline" onClick={handleBulkIgnore}>
                    Mark ignored
                  </Button>""", """                  <Button size="sm" variant="outline" className="text-destructive" onClick={() => setCancelIds(Array.from(selected))}>
                    Cancel selected
                  </Button>"""),
    ("""                                    <ShoppingCart className="h-3 w-3" /> Convert
                                  </Button>""", """                                    <ShoppingCart className="h-3 w-3" /> Convert
                                  </Button>
                                  <Button size="sm" variant="outline" className="h-7 gap-1 px-2 text-destructive" onClick={() => setCancelIds([l.id])} aria-label="Cancel order">
                                    <X className="h-3 w-3" /> Cancel
                                  </Button>"""),
    ("""                                        onClick={() => updateStatus.mutate({ id: l.id, admin_status: 'ignored' })}
                                      >Ignore</DropdownMenuItem>""", """                                        onClick={() => setCancelIds([l.id])}
                                      >Cancel order</DropdownMenuItem>"""),
    ("""                                <ShoppingCart className="h-3 w-3 mr-1" /> Convert
                              </Button>""", """                                <ShoppingCart className="h-3 w-3 mr-1" /> Convert
                              </Button>
                              <Button size="sm" variant="outline" className="flex-1 h-8 border-destructive/40 text-destructive" onClick={() => setCancelIds([l.id])}>
                                <X className="h-3 w-3 mr-1" /> Cancel
                              </Button>"""),
    ("      <AlertDialog open={!!confirm} onOpenChange={(o) => !o && setConfirm(null)}>", "      <IncompleteCancelDialog count={cancelIds.length} busy={cancelBusy} onConfirm={runCancel} onClose={() => setCancelIds([])} />\n\n      <AlertDialog open={!!confirm} onOpenChange={(o) => !o && setConfirm(null)}>"),
])
edit('src/components/admin/IncompleteLeadDrawer.tsx', [
    ("<XCircle className=\"h-3.5 w-3.5 mr-1\" /> Ignore", "<XCircle className=\"h-3.5 w-3.5 mr-1\" /> Cancel"),
])
edit('src/pages/admin/Orders.tsx', [
    ("""                          {order.customer_address}
                        </div>
                        <OrderBdCourierRating""", """                          {order.customer_address}
                        </div>
                        {((order as any).shipping_district || (order as any).shipping_thana) && (
                          <div className="mt-0.5 text-[11px] font-medium leading-snug text-emerald-700 dark:text-emerald-400" title="District · Thana">
                            📍 {[(order as any).shipping_district, (order as any).shipping_thana].filter(Boolean).join(' · ')}
                          </div>
                        )}
                        <OrderBdCourierRating"""),
])

# ---- admin UI refresh (cream + orange theme, light nav, 5-tab mobile bottom bar) ----
shutil.copy(here / 'admin-orange.css', root / 'src/components/admin/admin-orange.css')
_l = root / 'src/components/admin/AdminLayout.tsx'
_lt = _l.read_text()
if 'admin-orange.css' not in _lt:
    _lt = _lt.replace("import { authLog } from '@/lib/authTelemetry';", "import { authLog } from '@/lib/authTelemetry';\nimport './admin-orange.css';\nimport { usePendingOrdersCount } from '@/hooks/usePendingOrdersCount';\nimport { useLocation } from 'react-router-dom';\nimport { FileText } from 'lucide-react';", 1)
    _lt = _lt.replace("  const { data: myProfile } = useMyProfile();\n", "  const { data: myProfile } = useMyProfile();\n  const { data: pendingNav } = usePendingOrdersCount();\n  const navLoc = useLocation();\n", 1)
    _m = _re.search(r'        <nav aria-label="Quick navigation".*?</nav>', _lt, _re.S)
    if not _m:
        sys.exit('AdminLayout: bottom nav not found')
    _new = """        <nav aria-label="Quick navigation" className="admin-bnav">
          {[
            { to: '/admin', label: 'Home', icon: LayoutDashboard, on: navLoc.pathname === '/admin' },
            { to: '/admin/orders', label: 'Orders', icon: ShoppingCart, on: navLoc.pathname.startsWith('/admin/orders') && !navLoc.search.includes('tab=abandoned'), badge: pendingNav?.pendingCount || 0 },
            { to: '/admin/orders?tab=abandoned', label: 'Incomplete', icon: FileText, on: navLoc.pathname.startsWith('/admin/orders') && navLoc.search.includes('tab=abandoned') },
            { to: '/admin/customers', label: 'Customers', icon: Users, on: navLoc.pathname.startsWith('/admin/customers') },
          ].map((it) => (
            <NavLink key={it.to} to={it.to} className={it.on ? 'is-on' : ''}>
              <it.icon className="h-[22px] w-[22px]" />{it.label}{it.badge ? <em>{it.badge > 99 ? '99+' : it.badge}</em> : null}
            </NavLink>
          ))}
          <button type="button" onClick={() => setMobileOpen(true)} aria-label="Open full menu">
            <Menu className="h-[22px] w-[22px]" />Menu
          </button>
        </nav>"""
    _lt = _lt[:_m.start()] + _new + _lt[_m.end():]
    _l.write_text(_lt)

shutil.copy(here / 'useStackTables.ts', root / 'src/hooks/useStackTables.ts')
_lt = _l.read_text()
if 'useStackTables' not in _lt:
    _lt = _lt.replace("import './admin-orange.css';", "import './admin-orange.css';\nimport { useStackTables } from '@/hooks/useStackTables';", 1)
    _lt = _lt.replace("  const navLoc = useLocation();\n", "  const navLoc = useLocation();\n  useStackTables(isMobile);\n", 1)
    _l.write_text(_lt)

# ---- Orders: real mobile card list; blank-screen fix (visible loader while admin chunks load) ----
shutil.copy(here / 'AdminLoading.tsx', root / 'src/components/admin/AdminLoading.tsx')
_snip = (here / 'mobileOrderCards.snippet').read_text()
_o2 = root / 'src/pages/admin/Orders.tsx'
_ot = _o2.read_text()
if 'orders-mobile-list' not in _ot:
    if '<Table className="orders-table">' not in _ot:
        sys.exit('Orders: table anchor not found')
    _ot = _ot.replace('<Table className="orders-table">', _snip + '          <Table className="orders-table hidden md:table">', 1)
    _ot = _ot.replace("Phone, MapPin, ChevronDown, Pencil, MoreVertical } from 'lucide-react';", "Phone, MapPin, ChevronDown, Pencil, MoreVertical, MessageCircle } from 'lucide-react';", 1)
    _o2.write_text(_ot)
_lt = _l.read_text()
if 'AdminLoading' not in _lt:
    _lt = _lt.replace("import './admin-orange.css';", "import './admin-orange.css';\nimport AdminLoading from './AdminLoading';", 1)
    _lt = _lt.replace("          <div className=\"admin-page-enter\">\n            {children}\n          </div>", "          <div className=\"admin-page-enter\">\n            <Suspense fallback={<AdminLoading />}>{children}</Suspense>\n          </div>", 1)
    _lt = _lt.replace("                <div className=\"admin-page-enter\">\n                  {children}\n                </div>", "                <div className=\"admin-page-enter\">\n                  <Suspense fallback={<AdminLoading />}>{children}</Suspense>\n                </div>", 1)
    _lt = _lt.replace("<Suspense fallback={null}>\n                <MobileAdminSidebar", "<Suspense fallback={null}>\n                <MobileAdminSidebar", 1)
    _l.write_text(_lt)
_a = root / 'src/App.tsx'
_at = _a.read_text()
if 'AdminLoading' not in _at:
    _at = _at.replace('<Suspense fallback={null}>\n                <Routes>', "<Suspense fallback={typeof window !== 'undefined' && window.location.pathname.startsWith('/admin') ? <AdminLoadingFallback /> : null}>\n                <Routes>", 1)
    _at = _at.replace('import { lazy, Suspense } from "react";', 'import { lazy, Suspense } from "react";\nimport AdminLoadingFallback from "@/components/admin/AdminLoading";', 1)
    _a.write_text(_at)

# --- perf: visible fallback for lazy mobile sidebar + prefetch it on idle ---
_l3 = root / 'src/components/admin/AdminLayout.tsx'
_t3 = _l3.read_text()
if 'sidebar-fallback' not in _t3:
    _t3 = _t3.replace("<Suspense fallback={null}>\n                <MobileAdminSidebar", "<Suspense fallback={<div data-testid=\"sidebar-fallback\" className=\"p-6 text-sm text-muted-foreground\">Loading…</div>}>\n                <MobileAdminSidebar", 1)
    _t3 = _t3.replace("const MobileAdminSidebar = lazy(() => import('./MobileAdminSidebar'));", "const MobileAdminSidebar = lazy(() => import('./MobileAdminSidebar'));\nif (typeof window !== 'undefined') { const _pf = () => { import('./MobileAdminSidebar').catch(() => {}); }; ((window as any).requestIdleCallback || ((f: any) => setTimeout(f, 1500)))(_pf); }", 1)
    _l3.write_text(_t3)

# --- fix: usePendingOrdersCount is now used by several mounted components -> unique realtime channel per instance ---
_h = root / 'src/hooks/usePendingOrdersCount.ts'
_ht = _h.read_text()
if "pending-orders-count-rt-${" not in _ht:
    _ht = _ht.replace(".channel('pending-orders-count-rt')", ".channel(`pending-orders-count-rt-${Math.random().toString(36).slice(2)}`)", 1)
    _h.write_text(_ht)

# --- incomplete page: rewritten mobile cards ---
_ip = root / 'src/components/admin/IncompleteOrdersPanel.tsx'
_it = _ip.read_text()
if 'incomplete-mobile-list' not in _it:
    _s = _it.index('              <div className="md:hidden space-y-2">')
    _e = _it.index('            </>\n          )}\n        </TabsContent>', _s)
    _it = _it[:_s] + (pathlib.Path(__file__).parent / 'incompleteMobileCards.snippet').read_text() + _it[_e:]
    _ip.write_text(_it)

# --- mobile sidebar: same menu groups as desktop (role-filtered) + scrollable ---
_ms = root / 'src/components/admin/MobileAdminSidebar.tsx'
_mt = _ms.read_text()
if 'trackingMenuItems' not in _mt:
    _a = _mt.index('const ordersMenuItems = [')
    _b = _mt.index('const settingsSubItems')
    _new = """const ordersMenuItems = [
  { title: 'Dashboard', url: '/admin', icon: LayoutDashboard, badge: false },
  { title: 'Orders', url: '/admin/orders', icon: ShoppingCart, badge: true },
  { title: 'Customers', url: '/admin/customers', icon: Users, badge: false },
  { title: 'Reviews', url: '/admin/reviews', icon: Star, badge: false },
  { title: 'Coupons', url: '/admin/coupons', icon: Tag, badge: false },
];

const productsMenuItems = [
  { title: 'Products', url: '/admin/products', icon: Package },
  { title: 'Landing Pages', url: '/admin/landing-pages', icon: Globe },
  { title: 'Customer Reviews', url: '/admin/customer-reviews', icon: Globe },
  { title: 'Landing Sync', url: '/admin/landing-sync', icon: ShieldCheck },
  { title: 'Video Funnels', url: '/admin/video-funnels', icon: Clapperboard },
  { title: 'Spin Discount Funnels', url: '/admin/spin-funnels', icon: Gift },
  { title: 'Video Funnel Reviews', url: '/admin/video-funnels/reviews', icon: Clapperboard },
];

const teamMenuItems = [
  { title: 'User Roles', url: '/admin/user-roles', icon: KeyRound },
  { title: 'Activity Log', url: '/admin/activity-log', icon: Activity },
  { title: 'Fraud Protection', url: '/admin/fraud-dashboard', icon: ShieldCheck },
  { title: 'Blocked Entries', url: '/admin/blocked-entries', icon: Ban },
  { title: 'Security Alerts', url: '/admin/security-alerts', icon: ShieldCheck },
];

const trackingMenuItems = [
  { title: 'Analytics', url: '/admin/analytics', icon: Activity },
  { title: 'Landing Funnel', url: '/admin/landing-funnel', icon: Activity },
  { title: 'Operations', url: '/admin/operations', icon: Activity },
  { title: 'Tracking & Analytics', url: '/admin/tracking', icon: Activity },
  { title: 'Diagnostics', url: '/admin/diagnostics', icon: Activity },
];

"""
    _mt = _mt[:_a] + _new + _mt[_b:]
    _mt = _mt.replace("const { signOut, user } = useAuth();", "const { signOut, user, userRoles } = useAuth();\n  const filterByRole = <T extends { url: string },>(items: T[]) => items.filter((i) => canAccessRoute(userRoles, i.url));", 1)
    _mt = _mt.replace("import { usePendingOrdersCount }", "import { canAccessRoute } from '@/lib/adminAccess';\nimport { usePendingOrdersCount }", 1)
    _mt = _mt.replace("{renderGroup('Operations', ordersMenuItems)}\n          {renderGroup('Catalog', productsMenuItems)}\n          {renderGroup('Team', teamMenuItems)}",
      "{renderGroup('Operations', filterByRole(ordersMenuItems))}\n          {renderGroup('Catalog', filterByRole(productsMenuItems))}\n          {renderGroup('Team', filterByRole(teamMenuItems))}\n          {renderGroup('Analytics', filterByRole(trackingMenuItems))}", 1)
    _mt = _mt.replace('<ScrollArea className="flex-1">', '<ScrollArea className="flex-1 min-h-0 overflow-y-auto">', 1)
    _mt = _mt.replace('<div className="flex flex-col h-full bg-background">', '<div className="flex flex-col h-full max-h-[100dvh] min-h-0 bg-background">', 1)
    _ms.write_text(_mt)

# --- fix: lead product lookup selected product_images.is_primary (column missing in MariaDB schema) -> no products/images in Incomplete ---
_rp = root / 'src/lib/resolveLeadProduct.ts'
_rt = _rp.read_text()
if 'thumbnail_url' not in _rt:
    _rt = _rt.replace("'id, name, name_en, price, product_images(url, is_primary, sort_order)'", "'id, name, name_en, price, image_url, thumbnail_url, product_images(url, image_url, sort_order)'", 1)
    _rt = _rt.replace("image_url: imgs[0]?.url || null,", "image_url: p.image_url || p.thumbnail_url || imgs[0]?.url || imgs[0]?.image_url || null,", 1)
    _rp.write_text(_rt)

# --- orders: labelled Confirm button (same handler) ---
_o3 = root / 'src/pages/admin/Orders.tsx'
_t3o = _o3.read_text()
if 'orders-confirm-btn' not in _t3o:
    _old = '''                          <Button
                            size="icon"
                            className="h-8 w-8 rounded-full"
                            title="Approve (confirm order)" aria-label="Approve (confirm order)"
                            disabled={approvingId === order.id}
                            onClick={() => approveOrder(order)}
                          >
                            {approvingId === order.id ? <Loader2 className="h-4 w-4 animate-spin" /> : <Check className="h-4 w-4" />}
                          </Button>'''
    _new = '''                          <Button
                            size="sm"
                            className="orders-confirm-btn"
                            title="Approve (confirm order)" aria-label="Approve (confirm order)"
                            disabled={approvingId === order.id}
                            onClick={() => approveOrder(order)}
                          >
                            {approvingId === order.id ? <Loader2 className="h-4 w-4 animate-spin" /> : <Check className="h-4 w-4" />}<span>Confirm</span>
                          </Button>'''
    if _old not in _t3o: sys.exit('approve button anchor not found')
    _o3.write_text(_t3o.replace(_old, _new, 1))

# --- BD courier rating: borderless colored success/failed line + short report ---
shutil.copy(pathlib.Path(__file__).parent / 'OrderBdCourierRating.tsx', root / 'src/components/admin/orders/OrderBdCourierRating.tsx')

# --- BD rating click -> details popup (desktop row + mobile cards) ---
_o4 = root / 'src/pages/admin/Orders.tsx'
_t4 = _o4.read_text()
_t4 = _t4.replace('<OrderBdCourierRating phone={order.customer_phone} />', '<OrderBdCourierRating phone={order.customer_phone} onDetails={() => setRatingDetailPhone(order.customer_phone)} />')
_o4.write_text(_t4)

# --- details popup: BD Courier per-courier table on top ---
_rb = root / 'src/components/admin/orders/OrderRatingsBlock.tsx'
_rbt = _rb.read_text()
if 'expanded' not in _rbt:
    _rbt = _rbt.replace("  return <section className=\"space-y-4 text-sm\">\n", "  return <section className=\"space-y-4 text-sm\">\n    <div><p className=\"mb-1 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground\">BD Courier (all couriers)</p><OrderBdCourierRating phone={phone} expanded /></div>\n", 1)
    if 'OrderBdCourierRating }' not in _rbt:
        _rbt = "import { OrderBdCourierRating } from './OrderBdCourierRating';\n" + _rbt
    _rb.write_text(_rbt)

# --- Purchase is sent exactly once: no resend UI once Meta Purchase is 'sent' ---
_pb = root / 'src/components/admin/OrderPurchaseEventBadge.tsx'
_pbt = _pb.read_text()
_o = "const canRetry = ['confirmed', 'shipped', 'delivered'].includes(orderStatus || '');"
if _o in _pbt:
    _pb.write_text(_pbt.replace(_o, "const canRetry = s !== 'sent' && ['confirmed', 'shipped', 'delivered'].includes(orderStatus || '');", 1))
_dp = root / 'src/components/admin/TrackingDebugPanel.tsx'
_dpt = _dp.read_text()
_o = "onClick={resendMetaPurchase} disabled={busyKey === 'meta-purchase'}>"
if _o in _dpt:
    _dpt = _dpt.replace(_o, "onClick={resendMetaPurchase} disabled={busyKey === 'meta-purchase' || order.purchase_event_status === 'sent'}>", 1)
    _dpt = _dpt.replace("              Resend Meta Purchase\n", "              {order.purchase_event_status === 'sent' ? 'Already sent (once only)' : 'Send Meta Purchase'}\n", 1)
    _dp.write_text(_dpt)
_pbt = _pb.read_text()
_pbt = _pbt.replace("title={s === 'sent' ? 'Resend Facebook Purchase event' : 'Send Facebook Purchase event'}", "title=\"Send Facebook Purchase event\"")
_pb.write_text(_pbt)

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

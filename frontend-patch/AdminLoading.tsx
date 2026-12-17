/** Visible loading state for admin routes (replaces the blank white screen while a page chunk downloads). */
export default function AdminLoading() {
  return (
    <div className="flex min-h-[60vh] w-full flex-col items-center justify-center gap-4 bg-[hsl(30_33%_97%)] p-6" role="status" aria-label="Loading">
      <div className="h-10 w-10 animate-spin rounded-full border-4 border-[#FFE0C2] border-t-[#FF7A00]" />
      <div className="w-full max-w-sm space-y-3">
        <div className="h-4 w-1/2 animate-pulse rounded-full bg-[#F0E8E0]" />
        <div className="h-24 w-full animate-pulse rounded-2xl bg-[#F0E8E0]" />
        <div className="h-24 w-full animate-pulse rounded-2xl bg-[#F0E8E0]" />
      </div>
    </div>
  );
}

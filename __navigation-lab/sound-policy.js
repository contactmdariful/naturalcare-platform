export function checkoutDecision(event, origin) {
  const target = new URL('/v/sladak/order?preview=1', origin).href;
  if (!event.isTrusted) return { target, allowed: false, reason: 'untrusted-event' };
  // Existing checkout initializes the store/backend. Do not cross the isolation
  // boundary until a separate no-tracking staging checkout is available.
  return { target, allowed: false, reason: 'existing-checkout-requires-backend' };
}
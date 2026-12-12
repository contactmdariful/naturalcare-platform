/** Tapping-hand hint drawn over a round play button (CSS-only animation, see tapHint.css). Put inside a `.vtap-btn` element. */
const TapHint = () => (
  <svg className="vtap-hand" viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <path
      d="M26 8c0-2.2 1.8-4 4-4s4 1.8 4 4v20l4.5-2.4c2.4-1.3 5.4-.5 6.9 1.8l6.2 9.6c1.1 1.7 1.5 3.8 1.1 5.8l-2.2 11.4A8 8 0 0 1 42.6 61H30.4a8 8 0 0 1-6.2-3l-11-13.6c-1.6-2-1.2-4.9.9-6.3 1.7-1.2 4-1 5.5.4L26 43V8Z"
      fill="#fff" stroke="#111" strokeWidth="2.5" strokeLinejoin="round"
    />
  </svg>
);
export default TapHint;

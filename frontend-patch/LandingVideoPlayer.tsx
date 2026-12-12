import { useEffect, useMemo, useRef, useState } from 'react';
import { Play } from 'lucide-react';
import TapHint from '@/components/common/TapHint';
import '@/styles/tapHint.css';
import { parseVideoUrl, type VideoShape } from '@/lib/videoEmbed';

interface Props {
  url: string;
  poster?: string;
  /** 'auto' follows the link (Shorts / reels are vertical, files use their real size) */
  shape?: VideoShape | 'auto' | string;
  className?: string;
  title?: string;
}

/**
 * Plays an admin-supplied video link with sound. It tries to start by itself
 * (unmuted) once the visitor scrolls to it; if the browser blocks sound
 * autoplay, it simply stays paused with a big play button. It never mutes.
 */
const LandingVideoPlayer = ({ url, poster, shape = 'auto', className = '', title = 'Video' }: Props) => {
  const parsed = useMemo(() => parseVideoUrl(url), [url]);
  const boxRef = useRef<HTMLDivElement>(null);
  const videoRef = useRef<HTMLVideoElement>(null);
  const [inView, setInView] = useState(false);
  const [mounted, setMounted] = useState(false); // iframe providers
  const [playing, setPlaying] = useState(false);
  const [failed, setFailed] = useState(false);
  const [fileShape, setFileShape] = useState<VideoShape | null>(null);

  useEffect(() => { setMounted(false); setPlaying(false); setFailed(false); setFileShape(null); }, [parsed?.src]);

  useEffect(() => {
    const node = boxRef.current;
    if (!node || !parsed) return;
    if (typeof IntersectionObserver === 'undefined') { setInView(true); return; }
    const obs = new IntersectionObserver(([e]) => {
      if (e?.isIntersecting) { setInView(true); obs.disconnect(); }
    }, { threshold: 0.5 });
    obs.observe(node);
    return () => obs.disconnect();
  }, [parsed]);

  const playFile = () => {
    const v = videoRef.current;
    if (!v) return;
    v.muted = false;
    v.defaultMuted = false;
    const p = v.play();
    if (p && typeof p.catch === 'function') p.catch(() => setPlaying(false)); // browser blocked sound → stay paused
  };

  // Try to start once visible: unmuted file playback, or load the embedded player with autoplay.
  useEffect(() => {
    if (!inView || !parsed) return;
    if (parsed.kind === 'file') playFile();
  }, [inView, parsed]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!parsed) return null;
  const ytId = parsed.kind === 'youtube' ? parsed.src.match(/embed\/([A-Za-z0-9_-]+)/)?.[1] : null;
  const ytThumb = ytId ? `https://i.ytimg.com/vi/${ytId}/hqdefault.jpg` : undefined;

  const resolvedShape: VideoShape =
    shape === 'landscape' || shape === 'vertical' || shape === 'square'
      ? shape
      : parsed.kind === 'file' ? (fileShape || 'landscape') : parsed.shape;

  return (
    <div ref={boxRef} className={`lvp ${className}`} data-shape={resolvedShape} data-kind={parsed.kind}>
      {parsed.kind === 'file' ? (
        <>
          <video
            ref={videoRef}
            src={parsed.src}
            poster={poster || undefined}
            controls
            playsInline
            preload="metadata"
            aria-label={title}
            onPlay={() => setPlaying(true)}
            onPause={() => setPlaying(false)}
            onEnded={() => setPlaying(false)}
            onError={() => setFailed(true)}
            onLoadedMetadata={(e) => {
              const { videoWidth: w, videoHeight: h } = e.currentTarget;
              if (w && h) setFileShape(h > w * 1.15 ? 'vertical' : Math.abs(w - h) <= w * 0.15 ? 'square' : 'landscape');
            }}
          />
          {!playing && !failed && (
            <button type="button" className="lvp-play vtap-btn" onClick={playFile} aria-label="ভিডিও চালু করুন">
              <Play fill="currentColor" /><TapHint />
            </button>
          )}
        </>
      ) : mounted ? (
        <iframe
          src={parsed.src}
          title={title}
          allow="autoplay; encrypted-media; picture-in-picture; fullscreen; web-share; clipboard-write"
          allowFullScreen
          referrerPolicy="strict-origin-when-cross-origin"
          onError={() => setFailed(true)}
        />
      ) : (
        <button type="button" className="lvp-cover" onClick={() => setMounted(true)} aria-label="ভিডিও চালু করুন">
          {(poster || ytThumb) && <img src={poster || ytThumb} alt="" loading="lazy" />}
          <span className="lvp-play vtap-btn" aria-hidden><Play fill="currentColor" /><TapHint /></span>
          <span className="vtap-hint lvp-hint">ভিডিওটি দেখুন</span>
        </button>
      )}
      {failed && <p className="lvp-error">ভিডিওটি এই মুহূর্তে চালানো যাচ্ছে না</p>}
    </div>
  );
};

export default LandingVideoPlayer;

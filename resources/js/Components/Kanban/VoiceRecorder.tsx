import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError, sendForm } from '../../lib/kanban';
import { t as tr } from '../../lib/strings';

/** The server's cap is 5:00 (bridge.voice.max_seconds); recording stops on its own there. */
export const VOICE_MAX_SECONDS = 300;

/** Safari (iPhone) records mp4/AAC, Chrome and Firefox webm or ogg with Opus: the first one the browser takes wins. */
const MIME_PREFERENCE = ['audio/mp4', 'audio/mp4;codecs=mp4a.40.2', 'audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus'];

/** File types the upload picker offers (the server checks the content again). */
const ACCEPT = 'audio/*,.m4a,.mp3,.wav,.webm,.ogg,.oga,.opus,.aac,.flac';

/** mm:ss */
export const clock = (seconds: number) => {
  const s = Math.max(0, Math.floor(seconds));
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
};

export const canRecord = () => typeof window !== 'undefined' && !!navigator.mediaDevices?.getUserMedia && typeof window.MediaRecorder !== 'undefined';

function pickMime(): string | undefined {
  if (typeof MediaRecorder.isTypeSupported !== 'function') return undefined;
  return MIME_PREFERENCE.find((m) => MediaRecorder.isTypeSupported(m));
}

function extensionFor(mime: string): string {
  const m = mime.toLowerCase();
  if (m.includes('mp4') || m.includes('aac') || m.includes('m4a')) return 'm4a';
  if (m.includes('ogg')) return 'ogg';
  if (m.includes('mpeg') || m.includes('mp3')) return 'mp3';
  if (m.includes('wav')) return 'wav';
  return 'webm';
}

type Clip = { blob: Blob; name: string; url: string };
type State = 'idle' | 'starting' | 'recording' | 'ready' | 'sending';

/**
 * Voice comment controls under the comment box: Record (MediaRecorder, mic released as soon as it stops), or Upload
 * audio; then a preview player with Discard and Send. Sends `audio` + the same is_owner_input flag as a typed comment.
 * Record is hidden where the browser can't record; upload always works.
 */
export function VoiceRecorder({ url, asInput, onSent, onDirty }: { url: string; asInput: boolean; onSent: () => void; onDirty: (dirty: boolean) => void }) {
  const [state, setState] = useState<State>('idle');
  const [elapsed, setElapsed] = useState(0);
  const [clip, setClip] = useState<Clip | null>(null);
  const [err, setErr] = useState('');
  const [sent, setSent] = useState(false);
  const [supported] = useState(canRecord);
  const recorder = useRef<MediaRecorder | null>(null);
  const stream = useRef<MediaStream | null>(null);
  const timer = useRef<number | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const clipRef = useRef<Clip | null>(null);
  clipRef.current = clip;

  const releaseMic = useCallback(() => {
    if (timer.current !== null) { window.clearInterval(timer.current); timer.current = null; }
    stream.current?.getTracks().forEach((track) => track.stop());
    stream.current = null;
  }, []);

  const dropClip = useCallback(() => {
    if (clipRef.current) URL.revokeObjectURL(clipRef.current.url);
    setClip(null);
  }, []);

  // Unmount (drawer closed, other ticket): stop recording, release the mic, free the preview.
  useEffect(() => () => {
    const r = recorder.current;
    recorder.current = null;
    if (r && r.state !== 'inactive') { r.ondataavailable = null; r.onstop = null; r.stop(); }
    releaseMic();
    if (clipRef.current) URL.revokeObjectURL(clipRef.current.url);
  }, [releaseMic]);

  useEffect(() => { onDirty(state === 'starting' || state === 'recording' || clip !== null); }, [state, clip, onDirty]);
  useEffect(() => { if (!sent) return; const id = window.setTimeout(() => setSent(false), 6000); return () => window.clearTimeout(id); }, [sent]);

  const stop = useCallback(() => {
    const r = recorder.current;
    if (r && r.state !== 'inactive') r.stop();
    else releaseMic();
  }, [releaseMic]);

  const start = async () => {
    setErr(''); setSent(false); dropClip(); setState('starting');
    let media: MediaStream;
    try {
      media = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (e) {
      const name = e instanceof DOMException ? e.name : '';
      setErr(tr(name === 'NotAllowedError' || name === 'SecurityError' ? 'ticket.voice.denied' : name === 'NotFoundError' ? 'ticket.voice.noMic' : 'ticket.voice.micErr'));
      setState('idle');
      return;
    }
    stream.current = media;
    const mimeType = pickMime();
    let r: MediaRecorder;
    try {
      r = new MediaRecorder(media, { ...(mimeType ? { mimeType } : {}), audioBitsPerSecond: 64000 });
    } catch {
      releaseMic();
      setErr(tr('ticket.voice.micErr'));
      setState('idle');
      return;
    }
    const parts: Blob[] = [];
    r.ondataavailable = (e) => { if (e.data.size > 0) parts.push(e.data); };
    r.onstop = () => {
      releaseMic();
      recorder.current = null;
      const type = r.mimeType || mimeType || parts[0]?.type || 'audio/webm';
      const blob = new Blob(parts, { type });
      if (!blob.size) { setErr(tr('ticket.voice.micErr')); setState('idle'); return; }
      setClip({ blob, name: `voice.${extensionFor(type)}`, url: URL.createObjectURL(blob) });
      setState('ready');
    };
    recorder.current = r;
    const startedAt = Date.now();
    setElapsed(0);
    r.start(1000);
    setState('recording');
    timer.current = window.setInterval(() => {
      const s = (Date.now() - startedAt) / 1000;
      setElapsed(s);
      if (s >= VOICE_MAX_SECONDS) stop();
    }, 250);
  };

  const pick = (file: File | undefined) => {
    if (!file) return;
    setErr(''); setSent(false); dropClip();
    setClip({ blob: file, name: file.name, url: URL.createObjectURL(file) });
    setState('ready');
  };

  const discard = () => { dropClip(); setErr(''); setState('idle'); };

  const send = async () => {
    if (!clip || state === 'sending') return;
    setState('sending'); setErr('');
    const form = new FormData();
    form.append('audio', clip.blob, clip.name);
    form.append('is_owner_input', asInput ? '1' : '0');
    try {
      await sendForm(url, form);
      dropClip(); setState('idle'); setSent(true);
      onSent();
    } catch (e) {
      const detail = e instanceof ApiError ? (e.errors.audio?.[0] ?? (e.status !== 0 ? e.message : '')) : '';
      setErr(`${tr('ticket.voice.err')}${detail ? ` ${detail}` : ''}`);
      setState('ready'); // the clip is kept, so Send can be tried again
    }
  };

  return (
    <div className="vrec">
      {(state === 'idle' || state === 'starting') && (
        <div className="vrec-acts">
          {supported && <button className="gbtn" type="button" onClick={start} disabled={state === 'starting'}><IcMic />{tr('ticket.voice.record')}</button>}
          <button className="gbtn" type="button" onClick={() => fileRef.current?.click()}><IcUpload />{tr('ticket.voice.upload')}</button>
          <input ref={fileRef} type="file" accept={ACCEPT} hidden onChange={(e) => { pick(e.target.files?.[0]); e.target.value = ''; }} />
        </div>
      )}
      {state === 'recording' && (
        <div className="vrec-live">
          <span className="vrec-dot" aria-hidden="true" />
          <span className="vrec-time" role="timer" aria-live="off">{tr('ticket.voice.recording', { time: clock(elapsed) })}</span>
          <span className="hint">{tr('ticket.voice.limit', { time: clock(VOICE_MAX_SECONDS) })}</span>
          <button className="btn" type="button" onClick={stop}><IcStop />{tr('ticket.voice.stop')}</button>
        </div>
      )}
      {clip && (state === 'ready' || state === 'sending') && (
        <div className="vrec-clip">
          <audio controls preload="metadata" src={clip.url} aria-label={tr('ticket.voice.preview')} />
          <div className="vrec-acts">
            <button className="gbtn" type="button" onClick={discard} disabled={state === 'sending'}>{tr('ticket.voice.discard')}</button>
            <button className="btn" type="button" onClick={send} disabled={state === 'sending'}>{state === 'sending' ? tr('ticket.voice.sending') : tr('ticket.voice.send')}</button>
          </div>
        </div>
      )}
      {sent && <p className="ok-line" role="status">{tr('ticket.voice.sent')}</p>}
      {err && <p className="err-line" role="alert">✕ {err}</p>}
    </div>
  );
}

const IcMic = () => <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><rect x="5.5" y="1.75" width="5" height="8" rx="2.5" stroke="currentColor" strokeWidth="1.5" /><path d="M3.25 7.5a4.75 4.75 0 0 0 9.5 0M8 12.25v2" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" /></svg>;
const IcUpload = () => <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M8 10.5V2.5M4.75 5.75 8 2.5l3.25 3.25M2.75 10.5v2.25h10.5V10.5" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" /></svg>;
const IcStop = () => <svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true"><rect x="2.5" y="2.5" width="9" height="9" rx="1.5" fill="currentColor" /></svg>;

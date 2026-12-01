import { Head, Link, router } from '@inertiajs/react';
import { type FormEvent, useEffect, useId, useState } from 'react';
import '../../../css/usage-redesign.css';
import { AppTopBar } from '../../Components/Shell/AppTopBar';
import { clockTime, longDate } from '../../lib/dates';
import { fieldErrors, requestJson } from '../../lib/http';
import { t, type WebhookAgent, type WebhookConfig, type WebhookDelivery } from '../../lib/strings-webhooks';

type Selected = WebhookAgent & { deliveries: WebhookDelivery[] };

const when = (iso: string | null) => (iso ? `${longDate(iso)} ${clockTime(iso)}` : '—');
const pageUrl = (agentId: string) => `/agents/webhooks?agent=${encodeURIComponent(agentId)}`;
const apiUrl = (agentId: string, rest = '') => `/agents/webhooks/${encodeURIComponent(agentId)}${rest}`;
const reload = () => router.reload({ only: ['agents', 'selected'] });

/**
 * GET /agents/webhooks (workspace owner only): every Bridge agent with its webhook state; ?agent= opens the editor
 * (URL, write-only secret, on/off, event filter), "Send test", "Make a new secret", "Remove" and the delivery log.
 * The secret never comes back from the server except once, right after Bridge generated it.
 */
export default function AgentWebhooks({ agents, selected, events }: { agents: WebhookAgent[]; selected: Selected | null; events: string[] }) {
  return (
    <>
      <Head title={t('wh.title')} />
      <AppTopBar />
      <div className="bu">
        <main className="wrap">
          <div className="dhead">
            <div>
              <p className="sub"><Link href="/agents">{t('wh.back')}</Link></p>
              <h1>{t('wh.title')}</h1>
              <p className="summary">{t('wh.summary')}</p>
            </div>
          </div>
          <div className="wh-layout">
            <nav className="card wh-agents" aria-labelledby="wh-agents-h">
              <h2 id="wh-agents-h">{t('wh.agents')}</h2>
              {agents.length === 0 ? <p className="sub">{t('wh.agents.empty')}</p> : (
                <ul>
                  {agents.map((a) => (
                    <li key={a.id}>
                      <Link href={pageUrl(a.id)} preserveScroll aria-current={selected?.id === a.id ? 'page' : undefined}>
                        <span className="wh-agent-name">{a.name}</span>
                        <span className="wh-agent-meta">
                          <code>{a.id}</code> · {a.webhook === null ? t('wh.state.none') : a.webhook.enabled ? t('wh.state.on') : t('wh.state.off')}
                        </span>
                      </Link>
                    </li>
                  ))}
                </ul>
              )}
            </nav>
            <div className="wh-main">
              {selected === null ? <section className="card"><p className="sub">{t('wh.pick')}</p></section>
                : <WebhookEditor key={selected.id} agent={selected} events={events} />}
            </div>
          </div>
        </main>
      </div>
    </>
  );
}

function WebhookEditor({ agent, events }: { agent: Selected; events: string[] }) {
  const id = useId();
  const hook = agent.webhook;
  const [url, setUrl] = useState(hook?.url ?? '');
  const [secret, setSecret] = useState('');
  const [enabled, setEnabled] = useState(hook?.enabled ?? true);
  const [filter, setFilter] = useState<string[] | null>(hook?.events ?? null);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState<string | null>(null);
  const [shownSecret, setShownSecret] = useState<string | null>(null);

  useEffect(() => { setUrl(hook?.url ?? ''); setEnabled(hook?.enabled ?? true); setFilter(hook?.events ?? null); }, [hook?.url, hook?.enabled, hook?.events]);

  const fail = (message: string | undefined, fields?: Record<string, string[]>) => {
    setErrors({ ...fieldErrors(fields), ...(fields ? {} : { form: message ?? t('wh.actions.failed') }) });
    setNotice(null);
  };

  const save = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setErrors({});
    const body: Record<string, unknown> = { url: url.trim(), enabled, events: filter };
    if (secret !== '') body.secret = secret;
    const res = await requestJson<{ data: WebhookConfig & { secret?: string } }>('PUT', apiUrl(agent.id), body);
    setBusy(false);
    if (!res.ok) {
      fail(res.data.message ?? t('wh.form.error'), res.data.errors);
      return;
    }
    setSecret('');
    setShownSecret(res.data.data.secret ?? null);
    setNotice(t('wh.form.saved'));
    reload();
  };

  const act = async (method: 'POST' | 'DELETE', rest: string, done: string, confirmText?: string) => {
    if (confirmText && !window.confirm(confirmText)) return;
    setBusy(true);
    setErrors({});
    const res = await requestJson<{ data?: { secret?: string } }>(method, apiUrl(agent.id, rest));
    setBusy(false);
    if (!res.ok) {
      fail(res.data.message);
      return;
    }
    setShownSecret(res.data.data?.secret ?? null);
    setNotice(done);
    reload();
  };

  const toggleEvent = (name: string, on: boolean) => {
    const current = filter ?? events;
    const next = on ? [...current, name] : current.filter((n) => n !== name);
    setFilter(events.every((n) => next.includes(n)) ? null : events.filter((n) => next.includes(n)));
  };

  const err = (field: string) => (errors[field] ? { 'aria-invalid': true as const, 'aria-describedby': `${id}-${field}-err` } : { 'aria-invalid': false as const });

  return (
    <>
      <section className="card" aria-labelledby={`${id}-h`}>
        <div className="chead">
          <h2 id={`${id}-h`}>{t('wh.form.title', { name: agent.name })}</h2>
          <span className="sub"><code>{agent.id}</code>{agent.role ? ` · ${agent.role}` : ''}</span>
        </div>

        <form className="wh-form" onSubmit={save} aria-labelledby={`${id}-h`} noValidate>
          <div className="wh-field">
            <label htmlFor={`${id}-url`}>{t('wh.form.url')}</label>
            <input id={`${id}-url`} name="url" type="url" inputMode="url" required maxLength={2048} value={url}
              placeholder="https://" autoComplete="off" autoCorrect="off" autoCapitalize="none" spellCheck={false}
              onChange={(e) => { setUrl(e.target.value); setErrors((x) => ({ ...x, url: '' })); }} {...err('url')} />
            <p className="wh-hint">{t('wh.form.url.hint')}</p>
            {errors.url && <p id={`${id}-url-err`} className="ai-err">{errors.url}</p>}
          </div>

          <div className="wh-field">
            <label htmlFor={`${id}-secret`}>{t('wh.form.secret')}</label>
            <input id={`${id}-secret`} name="secret" type="password" minLength={16} maxLength={255} value={secret}
              placeholder={hook ? t('wh.form.secret.placeholder', { hint: hook.secret_hint }) : ''}
              autoComplete="off" autoCorrect="off" autoCapitalize="none" spellCheck={false}
              onChange={(e) => { setSecret(e.target.value); setErrors((x) => ({ ...x, secret: '' })); }} {...err('secret')} />
            <p className="wh-hint">{hook ? t('wh.form.secret.hintSet') : t('wh.form.secret.hintNew')}</p>
            {errors.secret && <p id={`${id}-secret-err`} className="ai-err">{errors.secret}</p>}
          </div>

          <div className="wh-check">
            <input id={`${id}-enabled`} name="enabled" type="checkbox" {...({ switch: '' } as object)} checked={enabled}
              onChange={(e) => setEnabled(e.target.checked)} />
            <label htmlFor={`${id}-enabled`}>{t('wh.form.enabled')}</label>
          </div>

          <fieldset className="wh-events">
            <legend>{t('wh.form.events')}</legend>
            <div className="wh-check">
              <input id={`${id}-all`} type="checkbox" checked={filter === null} onChange={(e) => setFilter(e.target.checked ? null : [])} />
              <label htmlFor={`${id}-all`}>{t('wh.form.events.all')}</label>
            </div>
            {events.map((name) => (
              <div className="wh-check" key={name}>
                <input id={`${id}-ev-${name}`} type="checkbox" name="events[]" value={name}
                  checked={filter === null || filter.includes(name)} onChange={(e) => toggleEvent(name, e.target.checked)} />
                <label htmlFor={`${id}-ev-${name}`}><code>{name}</code></label>
              </div>
            ))}
            {errors.events && <p className="ai-err">{errors.events}</p>}
          </fieldset>

          <div className="ai-actions">
            <button type="submit" className="btn primary" disabled={busy}>{busy ? t('wh.form.saving') : hook ? t('wh.form.save') : t('wh.form.create')}</button>
            {hook && (
              <>
                <button type="button" className="btn" disabled={busy} onClick={() => act('POST', '/test', t('wh.actions.tested'))}>{t('wh.actions.test')}</button>
                <button type="button" className="btn" disabled={busy} onClick={() => act('POST', '/rotate-secret', t('wh.form.saved'), t('wh.actions.rotate.confirm'))}>{t('wh.actions.rotate')}</button>
                <button type="button" className="btn" disabled={busy} onClick={() => act('DELETE', '', t('wh.actions.deleted'), t('wh.actions.delete.confirm'))}>{t('wh.actions.delete')}</button>
              </>
            )}
          </div>
        </form>

        <div role="status">
          {notice && <p className="ai-note ai-applied">{notice}</p>}
          {shownSecret && <OnceSecret secret={shownSecret} />}
        </div>
        {errors.form && <p className="ai-note ai-rejected" role="alert">{errors.form}</p>}
      </section>

      {hook && <DeliveryLog deliveries={agent.deliveries} />}
    </>
  );
}

function OnceSecret({ secret }: { secret: string }) {
  const [copied, setCopied] = useState(false);
  return (
    <div className="ai-note ai-pending wh-once">
      <p>{t('wh.secret.once')}</p>
      <code className="wh-secret">{secret}</code>
      <button type="button" className="btn" onClick={() => { void navigator.clipboard?.writeText(secret).then(() => setCopied(true)); }}>
        {copied ? t('wh.secret.copied') : t('wh.secret.copy')}
      </button>
    </div>
  );
}

function DeliveryLog({ deliveries }: { deliveries: WebhookDelivery[] }) {
  const id = useId();
  const status = (d: WebhookDelivery) => (d.status === 'pending' ? (d.attempts === 0 ? t('wh.status.pendingNew') : t('wh.status.pending')) : t(`wh.status.${d.status}`));
  return (
    <section className="card wh-log" aria-labelledby={`${id}-h`}>
      <div className="chead">
        <h2 id={`${id}-h`}>{t('wh.log.title')}</h2>
        <div className="right"><button type="button" className="abtn" onClick={reload}>{t('wh.log.refresh')}</button></div>
      </div>
      {deliveries.length === 0 ? <p className="sub">{t('wh.log.empty')}</p> : (
        <div className="wh-table" tabIndex={0} role="region" aria-labelledby={`${id}-cap`}>
          <table className="tbl">
            <caption id={`${id}-cap`} className="sr-only">{t('wh.log.caption', { n: deliveries.length })}</caption>
            <thead>
              <tr>
                <th scope="col">{t('wh.log.event')}</th>
                <th scope="col">{t('wh.log.time')}</th>
                <th scope="col">{t('wh.log.status')}</th>
                <th scope="col">{t('wh.log.code')}</th>
                <th scope="col">{t('wh.log.attempts')}</th>
                <th scope="col">{t('wh.log.error')}</th>
              </tr>
            </thead>
            <tbody>
              {deliveries.map((d) => (
                <tr key={d.id}>
                  <th scope="row"><code>{d.event}</code></th>
                  <td>{when(d.last_attempt_at ?? d.created_at)}</td>
                  <td className={`l wh-st wh-st-${d.status}`}>{status(d)}</td>
                  <td>{d.last_status_code ?? '—'}</td>
                  <td>{d.attempts}</td>
                  <td className="l wh-err">{d.last_error ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

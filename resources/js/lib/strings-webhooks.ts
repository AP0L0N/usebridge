// Agent webhooks page copy (/agents/webhooks). Same shape as strings.ts: the `S` map and the `t()` helper.
export const S = {
  'wh.title': 'Agent webhooks',
  'wh.summary': 'Bridge pings an agent’s webhook the moment something it cares about changes, so it doesn’t have to poll.',
  'wh.back': 'Agents',
  'wh.agents': 'Agents',
  'wh.agents.empty': 'No agents yet. Agents appear here once they have an id in Bridge (a PM, an assignee or an API token).',
  'wh.state.on': 'On',
  'wh.state.off': 'Off',
  'wh.state.none': 'Not set up',
  'wh.pick': 'Choose an agent to set up its webhook.',
  'wh.form.title': 'Webhook for {name}',
  'wh.form.url': 'URL',
  'wh.form.url.hint': 'https only. Bridge POSTs signed JSON here and doesn’t follow redirects.',
  'wh.form.secret': 'Signing secret',
  'wh.form.secret.hintNew': 'At least 16 characters. Leave it empty and Bridge makes one for you, shown once.',
  'wh.form.secret.hintSet': 'Leave it empty to keep the current secret. A new value replaces it.',
  'wh.form.secret.placeholder': 'set ({hint})',
  'wh.form.enabled': 'Send events',
  'wh.form.events': 'Events',
  'wh.form.events.all': 'All events (also new ones later)',
  'wh.form.save': 'Save webhook',
  'wh.form.create': 'Create webhook',
  'wh.form.saving': 'Saving…',
  'wh.form.saved': 'Webhook saved.',
  'wh.form.error': 'The webhook couldn’t be saved.',
  'wh.secret.once': 'Copy this secret now. Bridge won’t show it again:',
  'wh.secret.copy': 'Copy',
  'wh.secret.copied': 'Copied',
  'wh.actions.test': 'Send test',
  'wh.actions.testing': 'Sending…',
  'wh.actions.tested': 'Test queued. It shows in the log below once it’s sent (within a minute).',
  'wh.actions.rotate': 'Make a new secret',
  'wh.actions.rotate.confirm': 'Make a new secret? The current one stops working at once.',
  'wh.actions.delete': 'Remove webhook',
  'wh.actions.delete.confirm': 'Remove this webhook and its delivery log?',
  'wh.actions.deleted': 'Webhook removed.',
  'wh.actions.failed': 'That didn’t work. Try again.',
  'wh.log.title': 'Deliveries',
  'wh.log.caption': 'Latest {n} deliveries, newest first',
  'wh.log.refresh': 'Refresh',
  'wh.log.empty': 'No deliveries yet.',
  'wh.log.event': 'Event',
  'wh.log.time': 'Time',
  'wh.log.status': 'Result',
  'wh.log.code': 'HTTP',
  'wh.log.attempts': 'Attempts',
  'wh.log.error': 'Last error',
  'wh.status.pending': 'Retrying',
  'wh.status.pendingNew': 'Queued',
  'wh.status.delivered': 'Delivered',
  'wh.status.failed': 'Failed',
} as const;

export type WebhookStrKey = keyof typeof S;

export function t(key: WebhookStrKey, vars: Record<string, string | number> = {}): string {
  return S[key].replace(/\{(\w+)\}/g, (_, k: string) => String(vars[k] ?? `{${k}}`));
}

/** AgentWebhooks::present (never the secret). */
export type WebhookConfig = {
  agent_id: string;
  url: string;
  enabled: boolean;
  events: string[] | null;
  secret_set: boolean;
  secret_hint: string;
  last_delivery_at: string | null;
  last_status: string | null;
  last_status_code: number | null;
};

/** AgentWebhookDelivery::toView. */
export type WebhookDelivery = {
  id: string;
  event: string;
  status: 'pending' | 'delivered' | 'failed';
  attempts: number;
  last_status_code: number | null;
  last_error: string | null;
  created_at: string | null;
  last_attempt_at: string | null;
  delivered_at: string | null;
  next_retry_at: string | null;
};

export type WebhookAgent = { id: string; name: string; role: string | null; webhook: WebhookConfig | null };

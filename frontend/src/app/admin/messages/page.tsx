'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Select,
  Input,
  Pager,
  SearchBar,
  Spinner,
  useToast,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  communicationsService,
  formatDateTime,
  type ParentOption,
  type MessageThread,
  type MessageThreadSummary,
} from '@/lib/api/communications';

const SCOPE = 'admin' as const;

export default function AdminMessagesPage() {
  const { toast } = useToast();
  const [threads, setThreads] = useState<MessageThreadSummary[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [openThread, setOpenThread] = useState<MessageThread | null>(null);
  const [threadLoading, setThreadLoading] = useState(false);
  const [reply, setReply] = useState('');
  const [replying, setReplying] = useState(false);
  const [replyError, setReplyError] = useState('');
  const [showCompose, setShowCompose] = useState(false);
  const [compose, setCompose] = useState({ subject: '', body: '', recipient_id: '' });
  const [sending, setSending] = useState(false);
  const [composeError, setComposeError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [parents, setParents] = useState<ParentOption[]>([]);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const loadThreads = useCallback(async () => {
    try {
      const result = await communicationsService.getThreadsPage(SCOPE, {
        search: search || undefined,
        page,
        per_page: 20,
      });
      setThreads(result.items);
      setLastPage(result.lastPage);
      setTotal(result.total);
      setLoadError('');
    } catch (err) {
      setThreads(null);
      setLoadError(parseApiError(err, 'Could not load conversations.').message);
    }
  }, [search, page]);

  useEffect(() => {
    const run = async () => {
      await loadThreads();
      communicationsService
      .getMessageParents()
      .then(setParents)
      .catch(() => setParents([]));
    };
    void run();
  }, [loadThreads]);

  async function openConversation(threadId: number) {
    setThreadLoading(true);
    setReplyError('');
    try {
      // Opening a thread marks its incoming messages as read.
      setOpenThread(await communicationsService.getThread(SCOPE, threadId));
      await loadThreads();
    } catch (err) {
      setLoadError(parseApiError(err, 'Could not load this conversation.').message);
    } finally {
      setThreadLoading(false);
    }
  }

  async function handleReply(event: FormEvent) {
    event.preventDefault();
    if (!openThread) return;
    setReplying(true);
    setReplyError('');
    try {
      await communicationsService.replyToThread(SCOPE, openThread.id, reply.trim());
      setReply('');
      setOpenThread(await communicationsService.getThread(SCOPE, openThread.id));
      await loadThreads();
    } catch (err) {
      setReplyError(parseApiError(err, 'Could not send the reply.').message);
    } finally {
      setReplying(false);
    }
  }

  async function handleCompose(event: FormEvent) {
    event.preventDefault();
    setSending(true);
    setComposeError('');
    setFieldErrors({});
    try {
      const thread = await communicationsService.startThread(SCOPE, {
        subject: compose.subject.trim(),
        body: compose.body.trim(),
        recipient_id: compose.recipient_id ? Number(compose.recipient_id) : undefined,
      });
      setCompose({ subject: '', body: '', recipient_id: '' });
      setShowCompose(false);
      toast({ title: 'Message sent.', variant: 'success' });
      setOpenThread(thread);
      await loadThreads();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not send the message.');
      setComposeError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSending(false);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader title="Messages" subtitle="Parent conversations with the school office." />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void loadThreads()}>
              Retry
            </button>
          </Alert>
        )}

        <div>
          <Button variant={showCompose ? 'outline' : 'primary'} onClick={() => setShowCompose(!showCompose)}>
            {showCompose ? 'Close new message' : 'Message a parent'}
          </Button>
        </div>

        {showCompose && (
          <Card>
            <CardHeader>
              <CardTitle>New message</CardTitle>
            </CardHeader>
            <CardContent>
              <form onSubmit={handleCompose} className="space-y-4">
                {composeError && <Alert variant="error">{composeError}</Alert>}
                <Select
                  label="Parent"
                  name="recipient_id"
                  value={compose.recipient_id}
                  onChange={(e) => setCompose({ ...compose, recipient_id: e.target.value })}
                  placeholder="Choose a parent"
                  options={parents.map((p) => ({
                    value: String(p.id),
                    label: `${p.name} (${p.email})`,
                  }))}
                  error={fieldErrors.recipient_id}
                  required
                />
                <Input
                  label="Subject"
                  name="subject"
                  value={compose.subject}
                  onChange={(e) => setCompose({ ...compose, subject: e.target.value })}
                  error={fieldErrors.subject}
                  required
                />
                <Textarea
                  label="Message"
                  name="body"
                  value={compose.body}
                  onChange={(e) => setCompose({ ...compose, body: e.target.value })}
                  error={fieldErrors.body}
                  required
                />
                <Button type="submit" isLoading={sending}>
                  Send message
                </Button>
              </form>
            </CardContent>
          </Card>
        )}

        <SearchBar
          value={search}
          onSearch={(term) => {
            setSearch(term);
            setPage(1);
          }}
          placeholder="Search conversations by parent or subject"
        />

        <div className="grid gap-6 lg:grid-cols-2">
          <Card>
            <CardHeader>
              <CardTitle>Conversations</CardTitle>
            </CardHeader>
            <CardContent>
              {threads === null && !loadError ? (
                <div className="flex items-center gap-3 py-6">
                  <Spinner /> <span>Loading conversations…</span>
                </div>
              ) : threads !== null && threads.length === 0 ? (
                <EmptyState
                  title={search ? "No conversations match your search" : "No conversations yet"}
                  description="Parents have not started any conversations yet."
                />
              ) : (
                <ul className="divide-y">
                  {(threads ?? []).map((t) => (
                    <li key={t.id}>
                      <button
                        type="button"
                        onClick={() => void openConversation(t.id)}
                        className={`w-full py-3 text-left ${
                          openThread?.id === t.id ? 'font-medium' : ''
                        }`}
                      >
                        <span className="flex flex-wrap items-center gap-2">
                          <span>{t.subject || '(no subject)'}</span>
                          {t.unread_count > 0 && (
                            <Badge variant="primary">{t.unread_count} unread</Badge>
                          )}
                        </span>
                        <span className="mt-1 block text-sm text-neutral-600">
                          {t.counterpart_name ?? 'School'}
                          {t.updated_at ? ` · ${formatDateTime(t.updated_at)}` : ''}
                        </span>
                        {t.last_message && (
                          <span className="mt-1 block truncate text-sm text-neutral-500">
                            {t.last_message.body}
                          </span>
                        )}
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              <div className="mt-4">
                <Pager
                  page={page}
                  lastPage={lastPage}
                  total={total}
                  onPageChange={setPage}
                  itemLabel="conversations"
                />
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>
                {openThread ? openThread.subject || 'Conversation' : 'Conversation'}
              </CardTitle>
            </CardHeader>
            <CardContent>
              {threadLoading ? (
                <div className="flex items-center gap-3 py-6">
                  <Spinner /> <span>Loading conversation…</span>
                </div>
              ) : !openThread ? (
                <EmptyState
                  title="Select a conversation"
                  description="Choose a conversation on the left to read and reply."
                />
              ) : (
                <div className="space-y-4">
                  <ul className="space-y-3">
                    {openThread.messages.map((m) => (
                      <li key={m.id} className="rounded-lg border p-3">
                        <p className="text-sm font-medium">
                          {m.sender_name ?? 'Unknown'}
                          {m.sender_role ? (
                            <span className="ml-2 font-normal text-neutral-500">
                              {m.sender_role.replace('_', ' ')}
                            </span>
                          ) : null}
                        </p>
                        <p className="mt-1 whitespace-pre-wrap text-sm">{m.body}</p>
                        <p className="mt-1 text-xs text-neutral-500">
                          {formatDateTime(m.created_at)}
                          {m.read_at ? ' · Read' : ' · Unread'}
                        </p>
                      </li>
                    ))}
                  </ul>
                  <form onSubmit={handleReply} className="space-y-3">
                    {replyError && <Alert variant="error">{replyError}</Alert>}
                    <Textarea
                      label="Reply"
                      name="reply"
                      value={reply}
                      onChange={(e) => setReply(e.target.value)}
                      required
                    />
                    <Button type="submit" isLoading={replying}>
                      Send reply
                    </Button>
                  </form>
                </div>
              )}
            </CardContent>
          </Card>
        </div>
      </div>
    </AdminLayout>
  );
}

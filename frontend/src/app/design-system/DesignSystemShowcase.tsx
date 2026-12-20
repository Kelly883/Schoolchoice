'use client';

import { useState, type ReactNode } from 'react';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardFooter,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Modal,
  Select,
  Spinner,
  Table,
  TableBody,
  TableCaption,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  TableWrapper,
  Tabs,
  Textarea,
  useToast,
} from '@/components/ui';

function Section({
  title,
  children,
}: {
  title: string;
  children: ReactNode;
}) {
  return (
    <section aria-labelledby={`ds-${title.replace(/\W+/g, '-').toLowerCase()}`} className="space-y-4">
      <h2
        id={`ds-${title.replace(/\W+/g, '-').toLowerCase()}`}
        className="border-b border-neutral-200 pb-2 text-2xl font-semibold text-neutral-900"
      >
        {title}
      </h2>
      {children}
    </section>
  );
}

export function DesignSystemShowcase() {
  const { toast } = useToast();
  const [modalOpen, setModalOpen] = useState(false);
  const [textValue, setTextValue] = useState('');

  return (
    <div className="container-wide section space-y-12">
      <header className="page-header">
        <h1 className="page-header-title">Design System</h1>
        <p className="page-header-subtitle">
          Isolation page for shared UI primitives — every variant and state,
          for visual and accessibility verification. Not linked publicly.
        </p>
      </header>

      <Section title="Buttons">
        <div className="flex flex-wrap items-center gap-3">
          <Button variant="primary">Primary</Button>
          <Button variant="secondary">Secondary</Button>
          <Button variant="outline">Outline</Button>
          <Button variant="ghost">Ghost</Button>
          <Button variant="danger">Danger</Button>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <Button size="sm">Small</Button>
          <Button size="md">Medium</Button>
          <Button size="lg">Large</Button>
          <Button isLoading>Loading</Button>
          <Button disabled>Disabled</Button>
        </div>
      </Section>

      <Section title="Form controls">
        <div className="grid gap-6 md:grid-cols-2">
          <Input
            label="Text input"
            name="ds-text"
            placeholder="Placeholder"
            value={textValue}
            onChange={(event) => setTextValue(event.target.value)}
            helperText="Helper text"
          />
          <Input
            label="Input with error"
            name="ds-error"
            defaultValue="not-an-email"
            error="Enter a valid email address."
          />
          <Input label="Disabled input" name="ds-disabled" disabled defaultValue="Disabled" />
          <Select
            label="Select"
            name="ds-select"
            placeholder="Choose one"
            options={[
              { value: 'a', label: 'Option A' },
              { value: 'b', label: 'Option B' },
            ]}
          />
          <Textarea
            label="Textarea"
            name="ds-textarea"
            placeholder="Longer text…"
            helperText="Helper text"
          />
          <Textarea
            label="Textarea with error"
            name="ds-textarea-error"
            error="This field is required."
          />
        </div>
      </Section>

      <Section title="Badges">
        <div className="flex flex-wrap gap-2">
          <Badge variant="primary">Primary</Badge>
          <Badge variant="secondary">Secondary</Badge>
          <Badge variant="success">Success</Badge>
          <Badge variant="warning">Warning</Badge>
          <Badge variant="error">Error</Badge>
          <Badge variant="neutral">Neutral</Badge>
        </div>
      </Section>

      <Section title="Alerts">
        <div className="grid gap-4 md:grid-cols-2">
          <Alert variant="info" title="Information">
            An informational message.
          </Alert>
          <Alert variant="success" title="Success">
            The action completed.
          </Alert>
          <Alert variant="warning" title="Warning">
            Something needs attention. Warning token text:{' '}
            <span className="font-semibold text-warning">warning</span>
          </Alert>
          <Alert variant="error" title="Error">
            Something went wrong.
          </Alert>
        </div>
      </Section>

      <Section title="Cards">
        <div className="grid gap-4 md:grid-cols-2">
          <Card>
            <CardHeader>
              <CardTitle>Card title</CardTitle>
            </CardHeader>
            <CardContent>Card content with header and footer.</CardContent>
            <CardFooter>Card footer</CardFooter>
          </Card>
          <Card padded>Padded card without header/footer.</Card>
        </div>
      </Section>

      <Section title="Tabs">
        <Tabs
          ariaLabel="Example tabs"
          items={[
            {
              id: 'overview',
              label: 'Overview',
              content: <p className="text-neutral-600">Overview panel. Use arrow keys to move between tabs.</p>,
            },
            {
              id: 'details',
              label: 'Details',
              content: <p className="text-neutral-600">Details panel.</p>,
            },
            {
              id: 'disabled',
              label: 'Disabled',
              content: <p>Unreachable.</p>,
              disabled: true,
            },
          ]}
        />
      </Section>

      <Section title="Table">
        <TableWrapper label="Example table">
          <Table>
            <TableCaption>Example data — scrolls horizontally on small screens.</TableCaption>
            <TableHeader>
              <TableRow>
                <TableHead>Name</TableHead>
                <TableHead>Class</TableHead>
                <TableHead>Status</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow>
                <TableCell>Ada Example</TableCell>
                <TableCell>Primary 1</TableCell>
                <TableCell>
                  <Badge variant="success">Active</Badge>
                </TableCell>
              </TableRow>
              <TableRow>
                <TableCell>Ben Example</TableCell>
                <TableCell>Primary 2</TableCell>
                <TableCell>
                  <Badge variant="warning">Pending</Badge>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </TableWrapper>
      </Section>

      <Section title="Modal and toasts">
        <div className="flex flex-wrap gap-3">
          <Button onClick={() => setModalOpen(true)}>Open modal</Button>
          <Button
            variant="outline"
            onClick={() =>
              toast({ title: 'Saved', description: 'Your changes were saved.', variant: 'success' })
            }
          >
            Success toast
          </Button>
          <Button
            variant="outline"
            onClick={() =>
              toast({ title: 'Heads up', description: 'A warning toast.', variant: 'warning' })
            }
          >
            Warning toast
          </Button>
          <Button
            variant="outline"
            onClick={() =>
              toast({ title: 'Something failed', description: 'An error toast.', variant: 'error' })
            }
          >
            Error toast
          </Button>
          <Button
            variant="outline"
            onClick={() => toast({ title: 'For your information', variant: 'info' })}
          >
            Info toast
          </Button>
        </div>
        <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title="Example modal">
          <div className="space-y-4">
            <p className="text-sm leading-6 text-neutral-600">
              Focus is trapped inside the dialog; Escape closes it and focus
              returns to the button that opened it.
            </p>
            <Input label="Field inside modal" name="ds-modal-field" placeholder="Type here" />
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setModalOpen(false)}>
                Cancel
              </Button>
              <Button onClick={() => setModalOpen(false)}>Confirm</Button>
            </div>
          </div>
        </Modal>
      </Section>

      <Section title="Empty state and spinner">
        <div className="grid items-start gap-4 md:grid-cols-2">
          <Card>
            <EmptyState
              title="Nothing here yet"
              description="When items exist, they will appear in this space."
              action={<Button size="sm">Add item</Button>}
            />
          </Card>
          <div className="flex items-center gap-6 p-6">
            <Spinner size="sm" />
            <Spinner size="md" />
            <Spinner size="lg" />
          </div>
        </div>
      </Section>
    </div>
  );
}

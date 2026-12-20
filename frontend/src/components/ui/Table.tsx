import type {
  HTMLAttributes,
  ReactNode,
  TableHTMLAttributes,
  TdHTMLAttributes,
  ThHTMLAttributes,
} from 'react';
import { cn } from '@/lib/utils/cn';

/**
 * Table primitives over the shared .table styles. Compose as:
 *   <TableWrapper label="Enquiries">
 *     <Table>
 *       <TableCaption>…</TableCaption>
 *       <TableHeader><TableRow><TableHead>…</TableHead></TableRow></TableHeader>
 *       <TableBody><TableRow><TableCell>…</TableCell></TableRow></TableBody>
 *     </Table>
 *   </TableWrapper>
 * The wrapper scrolls horizontally on small screens and is a labelled
 * region so keyboard/screen-reader users can reach the scrolled area.
 */
export function TableWrapper({
  label,
  className,
  children,
  ...props
}: HTMLAttributes<HTMLDivElement> & { label?: string; children: ReactNode }) {
  return (
    <div
      className={cn('table-wrapper', className)}
      {...(label
        ? { role: 'region', 'aria-label': label, tabIndex: 0 }
        : {})}
      {...props}
    >
      {children}
    </div>
  );
}

export function Table({
  className,
  children,
  ...props
}: TableHTMLAttributes<HTMLTableElement>) {
  return (
    <table className={cn('table', className)} {...props}>
      {children}
    </table>
  );
}

export function TableCaption({
  className,
  children,
  ...props
}: HTMLAttributes<HTMLTableCaptionElement>) {
  return (
    <caption
      className={cn('px-4 py-3 text-left text-sm text-neutral-500', className)}
      {...props}
    >
      {children}
    </caption>
  );
}

export function TableHeader({
  className,
  children,
  ...props
}: HTMLAttributes<HTMLTableSectionElement>) {
  return (
    <thead className={className} {...props}>
      {children}
    </thead>
  );
}

export function TableBody({
  className,
  children,
  ...props
}: HTMLAttributes<HTMLTableSectionElement>) {
  return (
    <tbody className={className} {...props}>
      {children}
    </tbody>
  );
}

export function TableRow({
  className,
  children,
  ...props
}: HTMLAttributes<HTMLTableRowElement>) {
  return (
    <tr className={className} {...props}>
      {children}
    </tr>
  );
}

export function TableHead({
  className,
  scope = 'col',
  children,
  ...props
}: ThHTMLAttributes<HTMLTableCellElement>) {
  return (
    <th scope={scope} className={className} {...props}>
      {children}
    </th>
  );
}

export function TableCell({
  className,
  children,
  ...props
}: TdHTMLAttributes<HTMLTableCellElement>) {
  return (
    <td className={className} {...props}>
      {children}
    </td>
  );
}

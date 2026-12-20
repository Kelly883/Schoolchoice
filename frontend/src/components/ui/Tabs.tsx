'use client';

import {
  useId,
  useRef,
  useState,
  type KeyboardEvent,
  type ReactNode,
} from 'react';
import { cn } from '@/lib/utils/cn';

export interface TabItem {
  id: string;
  label: ReactNode;
  content: ReactNode;
  disabled?: boolean;
}

export interface TabsProps {
  items: TabItem[];
  /** Controlled active tab id. Omit for uncontrolled use. */
  value?: string;
  defaultValue?: string;
  onValueChange?: (id: string) => void;
  /** Accessible name for the tab list. */
  ariaLabel: string;
  className?: string;
}

/**
 * Accessible tabs (WAI-ARIA tabs pattern, automatic activation):
 * roving tabindex, ArrowLeft/ArrowRight/Home/End move and select,
 * disabled tabs are skipped. Panels are labelled by their tab.
 */
export function Tabs({
  items,
  value,
  defaultValue,
  onValueChange,
  ariaLabel,
  className,
}: TabsProps) {
  const baseId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
  const firstEnabled = items.find((item) => !item.disabled)?.id;
  const [internalValue, setInternalValue] = useState<string | undefined>(
    defaultValue ?? firstEnabled
  );
  const activeId =
    value !== undefined
      ? value
      : items.some((item) => item.id === internalValue && !item.disabled)
        ? internalValue
        : firstEnabled;
  const tabRefs = useRef<Map<string, HTMLButtonElement>>(new Map());

  const select = (id: string, focus = false) => {
    if (value === undefined) setInternalValue(id);
    onValueChange?.(id);
    if (focus) tabRefs.current.get(id)?.focus();
  };

  const onKeyDown = (event: KeyboardEvent<HTMLButtonElement>, index: number) => {
    const enabled = items
      .map((item, i) => ({ item, i }))
      .filter(({ item }) => !item.disabled);
    if (enabled.length === 0) return;
    const position = enabled.findIndex(({ i }) => i === index);
    let target: { item: TabItem; i: number } | undefined;
    switch (event.key) {
      case 'ArrowRight':
        target = enabled[(position + 1) % enabled.length];
        break;
      case 'ArrowLeft':
        target = enabled[(position - 1 + enabled.length) % enabled.length];
        break;
      case 'Home':
        target = enabled[0];
        break;
      case 'End':
        target = enabled[enabled.length - 1];
        break;
      default:
        return;
    }
    event.preventDefault();
    select(target.item.id, true);
  };

  const activeItem = items.find((item) => item.id === activeId);

  return (
    <div className={className}>
      <div role="tablist" aria-label={ariaLabel} className="tabs-list">
        {items.map((item, index) => {
          const selected = item.id === activeId;
          return (
            <button
              key={item.id}
              ref={(el) => {
                if (el) tabRefs.current.set(item.id, el);
                else tabRefs.current.delete(item.id);
              }}
              type="button"
              role="tab"
              id={`${baseId}-tab-${item.id}`}
              aria-selected={selected}
              aria-controls={`${baseId}-panel-${item.id}`}
              aria-disabled={item.disabled || undefined}
              disabled={item.disabled}
              tabIndex={selected ? 0 : -1}
              className={cn(
                'tab',
                selected && 'tab-active',
                item.disabled && 'cursor-not-allowed opacity-50 hover:text-neutral-500'
              )}
              onClick={() => select(item.id)}
              onKeyDown={(event) => onKeyDown(event, index)}
            >
              {item.label}
            </button>
          );
        })}
      </div>
      {activeItem && (
        <div
          role="tabpanel"
          id={`${baseId}-panel-${activeItem.id}`}
          aria-labelledby={`${baseId}-tab-${activeItem.id}`}
          tabIndex={0}
          className="tab-panel"
        >
          {activeItem.content}
        </div>
      )}
    </div>
  );
}

/**
 * Renders a JSON-LD script tag (native <script>, per Next.js docs —
 * structured data is not executable code). `<` is escaped so a
 * settings value can never break out of the script element.
 */
export function JsonLd({ data }: { data: Record<string, unknown> }) {
  return (
    <script
      type="application/ld+json"
      dangerouslySetInnerHTML={{
        __html: JSON.stringify(data).replace(/</g, '\\u003c'),
      }}
    />
  );
}

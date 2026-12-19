import type { PublicTestimonial } from '@/lib/public-site';

/**
 * Homepage testimonials, admin-managed (Admin → Testimonials).
 * Renders nothing until the school publishes real testimonials —
 * no placeholder quotes are ever shown.
 */
export function TestimonialsSection({
  testimonials,
}: {
  testimonials: PublicTestimonial[];
}) {
  if (testimonials.length === 0) return null;

  return (
    <section className="section bg-neutral-50" aria-labelledby="testimonials-heading">
      <div className="container-wide">
        <h2
          id="testimonials-heading"
          className="text-3xl md:text-4xl font-bold text-neutral-900 mb-12 text-center"
        >
          What Our Families Say
        </h2>
        <ul className="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
          {testimonials.map((testimonial) => (
            <li key={testimonial.id}>
              <figure className="card card-padded h-full">
                <blockquote className="text-neutral-700 leading-relaxed">
                  “{testimonial.quote}”
                </blockquote>
                <figcaption className="mt-4">
                  <span className="font-semibold text-neutral-900">
                    {testimonial.author_name}
                  </span>
                  {testimonial.author_role && (
                    <span className="block text-sm text-neutral-500">
                      {testimonial.author_role}
                    </span>
                  )}
                </figcaption>
              </figure>
            </li>
          ))}
        </ul>
      </div>
    </section>
  );
}

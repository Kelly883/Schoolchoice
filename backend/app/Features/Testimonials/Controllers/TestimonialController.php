<?php

namespace App\Features\Testimonials\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Testimonial;
use Illuminate\Http\JsonResponse;

/**
 * Public testimonials for the homepage: published only, admin sort
 * order. Empty list = the homepage hides the section (no invented
 * testimonials are ever seeded or substituted).
 */
class TestimonialController extends Controller
{
    public function index(): JsonResponse
    {
        $items = Testimonial::published()
            ->ordered()
            ->limit(24)
            ->get()
            ->map(fn (Testimonial $t) => [
                'id' => $t->id,
                'author_name' => $t->author_name,
                'author_role' => $t->author_role,
                'quote' => $t->quote,
            ]);

        return response()->json(['success' => true, 'data' => $items]);
    }
}

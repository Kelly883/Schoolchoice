<?php

return [
    /*
    |--------------------------------------------------------------------------
    | School tours
    |--------------------------------------------------------------------------
    | Maximum non-cancelled tour bookings sharing one preferred_date +
    | preferred_time slot. A per-school override may be stored in
    | school_settings.tour_capacity_per_slot (admin settings); when that
    | is null this config/env value applies. 0 or negative disables the
    | capacity check (unlimited).
    */
    'tour_capacity_per_slot' => (int) env('TOUR_CAPACITY_PER_SLOT', 20),

    /*
    |--------------------------------------------------------------------------
    | Admission acceptance deadline
    |--------------------------------------------------------------------------
    | Days after the decision date by which an accepted applicant is
    | asked to confirm acceptance (admission-letter {acceptance_deadline}
    | placeholder / next-steps section). Per-school override:
    | school_settings.admission_acceptance_deadline_days.
    */
    'admission_acceptance_deadline_days' => (int) env('ADMISSION_ACCEPTANCE_DEADLINE_DAYS', 14),
];

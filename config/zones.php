<?php

/*
 * Admin-defined zones and the locations inside each zone.
 *
 * The enroll-device form, its validation and the dashboard filter all read
 * this file, so every device ends up with a consistent zone/location value.
 * Replace the sample entries below with your real ones.
 */
return [
    'Chennai' => ['Head Office', 'Guindy Branch', 'OMR Branch'],
    'Bengaluru' => ['Head Office', 'Whitefield Branch'],
    'Coimbatore' => ['Head Office'],
];

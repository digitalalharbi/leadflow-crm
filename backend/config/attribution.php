<?php

return [
    /*
     * How far back before a lead was accepted a touch may still be credited. A touch older than this is kept in the
     * history and shown as the first documented touch, but it is not the one the lead is credited to. Thirty days.
     */
    'window_days' => (int) env('ATTRIBUTION_WINDOW_DAYS', 30),
];

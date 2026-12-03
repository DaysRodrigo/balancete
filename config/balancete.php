<?php

return [

    /*
     * LLM categorizations below this confidence go to the review queue.
     * Starting value; the evals (card #15) calibrate it.
     */
    'review_threshold' => (float) env('BALANCETE_REVIEW_THRESHOLD', 0.7),

];

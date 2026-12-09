<?php

return [
    'station' => strtoupper(trim((string) env('OPENCMU_HOPPIE_STATION', ''))),
    'airline_icao' => strtoupper(trim((string) env('OPENCMU_AIRLINE_ICAO', ''))),
];

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rentals:digest')
    ->dailyAt('08:00')
    ->timezone('America/Sao_Paulo');

Schedule::command('rentals:semanal')
    ->weeklyOn(1, '08:00')
    ->timezone('America/Sao_Paulo');

Schedule::command('rentals:mensal')
    ->monthlyOn(1, '08:00')
    ->timezone('America/Sao_Paulo');

Schedule::command('rentals:sync-airbnb')
    ->hourly();

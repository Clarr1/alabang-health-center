<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/** @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function registrationHouseholdData(array $overrides = []): array
{
    return array_replace([
        'label' => 'Registration Family', 'address' => 'Alabang, Muntinlupa City', 'family_count' => 1,
        'residency_years' => 0, 'previous_address' => 'N/A', 'home_ownership' => 'Own',
        'water_source' => 'Individual Connection', 'drinking_water' => 'Maynilad',
        'toilet_facility' => 'Pour/Flush Toilet Connected to Septic Tank', 'garbage_disposal' => 'Collected',
        'income_source' => 'N/A', 'multi_income' => 'No', 'average_income' => 0,
    ], $overrides);
}

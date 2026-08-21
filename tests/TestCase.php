<?php

namespace Tests;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\Attributes\Seeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

#[Seeder(DatabaseSeeder::class)]
abstract class TestCase extends BaseTestCase
{
    //
}

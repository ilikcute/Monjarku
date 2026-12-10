<?php

use function Pest\Laravel\get;

test('guest is redirected to login page', function () {
    get('/')->assertRedirect('/login');
});

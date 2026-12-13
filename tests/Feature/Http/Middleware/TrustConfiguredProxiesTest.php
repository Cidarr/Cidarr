<?php

test('trusts forwarded HTTPS headers from private networks by default', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.17.0.1'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'cidarr.example.com',
            'X-Forwarded-Port' => '443',
        ])
        ->get('http://localhost:5656/')
        ->assertRedirect('https://cidarr.example.com/setup');
});

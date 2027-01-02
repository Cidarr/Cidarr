<?php

arch('Laravel helpers are used instead of plain PHP functions')
    ->expect([
        'array_filter', 'array_map', 'array_unique', 'ksort', 'usort',
        'explode', 'implode', 'preg_match', 'preg_replace', 'str_contains', 'str_replace', 'str_starts_with', 'strtolower',
        'basename', 'file_put_contents', 'glob', 'pathinfo', 'unlink',
        'date', 'gmdate', 'strtotime', 'number_format',
    ])
    ->not->toBeUsed();

arch('processes and HTTP requests go through Laravel')
    ->expect(['curl_init', 'exec', 'passthru', 'popen', 'proc_open', 'shell_exec', 'system'])
    ->not->toBeUsed();

arch('only config files read environment variables')
    ->expect(['env', 'getenv'])
    ->not->toBeUsed();

arch('no debug calls are left behind')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

arch('actions are final')
    ->expect('App\Actions')
    ->toBeFinal();

arch('data objects are final and readonly')
    ->expect('App\Data')
    ->toBeFinal()
    ->toBeReadonly();

arch('support classes are final')
    ->expect('App\Support')
    ->toBeFinal();

arch('the app has no interfaces')
    ->expect('App')
    ->not->toBeInterfaces();

arch('the app has no traits')
    ->expect('App')
    ->not->toBeTraits();

<?php

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

uses()->group('route-permission-scan');

/*
 * Penjaga target route: setiap route yang menunjuk controller wajib menunjuk metode publik yang
 * benar-benar ada. Route ke metode yang tidak ada tetap terdaftar, lalu selalu dijawab 500.
 */

/**
 * Peta route ke target controller-nya. Closure dan controller bawaan framework (mis. ViewController,
 * Fortify, Sanctum) dilewati. Kelas di luar `App\` tidak dilewati begitu saja: controller yang lupa
 * di-`use` di berkas route terbaca sebagai kelas tanpa namespace dan harus ikut tertangkap.
 *
 * @return array<string, array{0: string, 1: string}> "METHOD uri" => [kelas, metode]
 */
function routeControllerTargets(): array
{
    $targets = [];

    /** @var Route $route */
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $uses = $route->getAction('uses');

        if (! is_string($uses)) {
            continue;
        }

        [$controller, $method] = Str::parseCallback($uses, '__invoke');
        $controller = ltrim($controller, '\\');

        if (Str::startsWith($controller, ['Illuminate\\', 'Laravel\\'])) {
            continue;
        }

        $targets[implode('|', $route->methods()) . ' ' . $route->uri()] = [$controller, $method];
    }

    ksort($targets);

    return $targets;
}

/**
 * Sengaja memakai reflection, bukan is_callable(): dengan nama kelas (tanpa instance),
 * is_callable() bernilai false untuk metode instance yang sah.
 */
function routeTargetExists(string $controller, string $method): bool
{
    return method_exists($controller, $method)
        && (new ReflectionMethod($controller, $method))->isPublic();
}

it('memindai minimal satu route yang menunjuk controller', function () {
    expect(routeControllerTargets())->not->toBeEmpty();
});

it('setiap route controller menunjuk metode publik yang ada', function () {
    $broken = collect(routeControllerTargets())
        ->reject(fn (array $target): bool => routeTargetExists(...$target))
        ->map(fn (array $target, string $route): string => "{$route} -> {$target[0]}@{$target[1]}")
        ->values()
        ->all();

    expect($broken)->toBe([]);
});

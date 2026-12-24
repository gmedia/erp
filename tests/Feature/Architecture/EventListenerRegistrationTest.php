<?php

use App\Listeners\DispatchGenericNotification;
use App\Listeners\SendApprovalRequestNotifications;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

uses()->group('architecture');

/*
 * EventServiceProvider is the only place that registers listeners; event discovery is off.
 * A listener registered twice runs twice (double alerts, double log rows), and one that is
 * registered nowhere silently never runs.
 */

/**
 * Class of a raw listener, whatever form it was registered in: `Class`, `Class@method` or
 * `[Class, 'method']`. The method is dropped on purpose: `Class` is the same as `Class@handle`, and
 * DispatchGenericNotification::handle() calls its own handleCreated/handleApproved/handleRejected.
 * Closures have no class.
 */
function rawListenerClass(mixed $listener): ?string
{
    if (is_array($listener)) {
        $listener = $listener[0];
    }

    return match (true) {
        $listener instanceof Closure => null,
        is_object($listener) => $listener::class,
        default => explode('@', $listener)[0],
    };
}

/**
 * @param  array<string, list<mixed>>  $rawListeners
 * @return list<string> "event => listener" for each listener that runs more than once
 */
function duplicateAppListeners(array $rawListeners): array
{
    $duplicates = [];

    foreach ($rawListeners as $event => $listeners) {
        $classes = array_filter(array_map(rawListenerClass(...), $listeners));

        foreach (array_count_values($classes) as $class => $count) {
            if ($count > 1 && str_starts_with($class, 'App\\')) {
                $duplicates[] = "{$event} => {$class}";
            }
        }
    }

    return $duplicates;
}

test('no app listener runs more than once for one event', function () {
    expect(duplicateAppListeners(Event::getRawListeners()))->toBe([]);
});

test('the duplicate check recognises every registration form', function (array $listeners) {
    expect(duplicateAppListeners(['event' => $listeners]))->toHaveCount(1);
})->with([
    'class and class@handle' => [[SendApprovalRequestNotifications::class, SendApprovalRequestNotifications::class . '@handle']],
    'string and array' => [[SendApprovalRequestNotifications::class, [SendApprovalRequestNotifications::class, 'handle']]],
    'handle and the handler it calls' => [[DispatchGenericNotification::class, DispatchGenericNotification::class . '@handleCreated']],
]);

test('every class in app/Listeners is registered', function () {
    $registered = collect(Event::getRawListeners())
        ->flatten(1)
        ->map(rawListenerClass(...))
        ->unique();

    $listeners = collect(File::allFiles(app_path('Listeners')))
        ->map(fn (SplFileInfo $file): string => 'App\\Listeners\\' . str_replace(
            ['/', '.php'],
            ['\\', ''],
            $file->getRelativePathname(),
        ))
        ->filter(fn (string $class): bool => (new ReflectionClass($class))->isInstantiable());

    expect($listeners)->not->toBeEmpty()
        ->and($listeners->diff($registered)->values()->all())->toBe([]);
});

test('the verification email listener is registered once', function () {
    $listeners = array_filter(
        Event::getRawListeners()[Registered::class] ?? [],
        fn (mixed $listener): bool => rawListenerClass($listener) === SendEmailVerificationNotification::class,
    );

    expect($listeners)->toHaveCount(1);
});

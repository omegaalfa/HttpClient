<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Http;

use InvalidArgumentException;
use LogicException;
use Omegaalfa\Loop\BoundedChannel;
use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\Task;
use Throwable;

/**
 * @phpstan-template T
 * @phpstan-param Task<T> $task
 * @phpstan-return T
 * @throws Throwable
 */
function await(Task $task): mixed
{
    Loop::get()->taskObserved($task);

    try {
        return $task->await();
    } catch (LogicException $diagnostic) {
        // The loop may report a failed task before Task::await() can rethrow
        // its original exception when driving from top-level code.
        $taskError = $task->getError();
        if ($task->getState() === Task::FAILED && $taskError instanceof Throwable) {
            Loop::get()->taskObserved($task);
            throw $taskError;
        }

        throw $diagnostic;
    }
}

/**
 * @param array<array-key, mixed> $tasks
 * @return array<array-key, mixed>
 */
function awaitAll(array $tasks): array
{
    foreach ($tasks as $task) {
        if (!$task instanceof Task) {
            throw new InvalidArgumentException('awaitAll expects only Task instances');
        }

    }

    $results = [];
    $errors = [];
    foreach ($tasks as $key => $task) {
        Loop::get()->taskObserved($task);
        try {
            $results[$key] = $task->await();
        } catch (Throwable $error) {
            Loop::get()->taskObserved($task);
            if ($task->getState() === Task::FAILED && $task->getError() !== null) {
                $error = $task->getError();
            }
            $errors[$key] = $error;
        }
    }

    if ($errors !== []) {
        $firstError = array_values($errors)[0] ?? null;
        if (!$firstError instanceof Throwable) {
            throw new LogicException('awaitAll collected an invalid task error');
        }
        throw $firstError;
    }

    return $results;
}

/**
 * Return the first task to settle, preserving its key and value.
 * A rejected first task is rethrown, matching Task::await().
 *
 * @param array<string|int, Task<mixed>> $tasks
 * @return array{key: string|int, value: mixed}
 */
function awaitAny(array $tasks): array
{
    if ($tasks === []) {
        throw new InvalidArgumentException('awaitAny expects at least one Task');
    }

    foreach ($tasks as $task) {
        if (!$task instanceof Task) {
            throw new InvalidArgumentException('awaitAny expects only Task instances');
        }

    }

    $channel = new BoundedChannel(count($tasks));
    $observers = [];
    foreach ($tasks as $key => $task) {
        $observers[] = new Task(static function () use ($key, $task, $channel): void {
            try {
                $result = ['key' => $key, 'value' => $task->await()];
            } catch (Throwable $error) {
                Loop::get()->taskObserved($task);
                $result = ['key' => $key, 'error' => $error];
            }

            $channel->send($result);
        });
    }

    try {
        /** @var array{key: string|int, value?: mixed, error?: Throwable} $winner */
        $winner = new Task(static fn (): mixed => $channel->receive())->await();
    } catch (Throwable $e) {
        throw $e;
    } finally {
        foreach ($observers as $observer) {
            $observer->cancel();
        }
    }

    if (isset($winner['error'])) {
        throw $winner['error'];
    }

    return ['key' => $winner['key'], 'value' => $winner['value'] ?? null];
}

/** @param array<string|int, Task<mixed>> $tasks
 * @throws Throwable
 */
function race(array $tasks): mixed
{
    return awaitAny($tasks)['value'];
}

/**
 * @param array<string|int, Task<mixed>> $tasks
 * @return array<array-key, array{state: 'fulfilled', value: mixed}|array{state: 'rejected', reason: Throwable}>
 */
function awaitSettled(array $tasks): array
{
    foreach ($tasks as $task) {
        if (!$task instanceof Task) {
            throw new InvalidArgumentException('awaitSettled expects only Task instances');
        }

    }

    $aggregate = new Task(static function () use ($tasks): array {
        $results = [];
        foreach ($tasks as $key => $task) {
            try {
                $results[$key] = [
                    'state' => 'fulfilled',
                    'value' => $task->await(),
                ];
            } catch (Throwable $exception) {
                Loop::get()->taskObserved($task);
                $results[$key] = [
                    'state' => 'rejected',
                    'reason' => $task->getError() ?? $exception,
                ];
            }
        }

        return $results;
    });

    return $aggregate->await();
}

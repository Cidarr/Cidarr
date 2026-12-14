<?php

namespace App\Http\Controllers\System;

use App\Enums\SystemEventLevel;
use App\Http\Controllers\Controller;
use App\Models\SystemEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EventsController extends Controller
{
    private const int DEFAULT_PAGE_SIZE = 50;

    private const int MIN_PAGE_SIZE = 5;

    private const int MAX_PAGE_SIZE = 250;

    private const string PAGE_SIZE_COOKIE = 'cidarr_page_size_events';

    public function index(Request $request): Response
    {
        $levelFilter = SystemEventLevel::tryFrom($request->string('level')->toString());

        $query = SystemEvent::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($levelFilter !== null) {
            $query->where('level', $levelFilter);
        }

        $pageSize = $this->resolvePageSize($request);
        $paginator = (clone $query)->paginate($pageSize)->withQueryString();

        if ($paginator->isEmpty() && $paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $paginator = (clone $query)
                ->paginate($pageSize, ['*'], 'page', $paginator->lastPage())
                ->withQueryString();
        }

        return Inertia::render('system/Events', [
            'levelFilter' => $levelFilter?->value,
            'pageSize' => $pageSize,
            'totalEvents' => SystemEvent::query()->count(),
            'events' => [
                'data' => $paginator->getCollection()->map(fn (SystemEvent $event): array => [
                    'id' => $event->id,
                    'level' => $event->level->value,
                    'levelLabel' => $event->level->label(),
                    'component' => $event->component,
                    'message' => $event->message,
                    'context' => $event->context,
                    'exception' => $event->exception,
                    'createdAt' => $event->created_at->toIso8601String(),
                ])->values()->all(),
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
                'prevPageUrl' => $paginator->previousPageUrl(),
                'nextPageUrl' => $paginator->nextPageUrl(),
            ],
        ]);
    }

    public function destroy(): RedirectResponse
    {
        SystemEvent::query()->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Events cleared.')]);

        return back();
    }

    private function resolvePageSize(Request $request): int
    {
        $raw = $request->query('perPage') ?? $request->cookie(self::PAGE_SIZE_COOKIE);

        if (! is_numeric($raw)) {
            return self::DEFAULT_PAGE_SIZE;
        }

        return max(self::MIN_PAGE_SIZE, min(self::MAX_PAGE_SIZE, (int) $raw));
    }
}

<?php

namespace App\Http\Controllers\Web;

use App\Models\Event;
use App\Models\NotificationDelivery;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EventController extends WebController
{
    public function index(Request $request): View
    {
        $events = Event::query()->visibleTo($this->user($request))
            ->with(['customer', 'site', 'firewall', 'gateway', 'collector'])
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->when($request->query('severity'), fn ($q, $s) => $q->where('severity', $s))
            ->when($request->query('firewall'), fn ($q, $f) => $q->where('firewall_id', (int) $f))
            ->orderByDesc('occurred_at')->limit(2000)->get();

        return view('events.index', ['events' => $events, 'types' => Event::TYPES]);
    }

    public function show(Request $request, Event $event): View
    {
        $this->requireVisible($request, $event);
        $event->load(['customer', 'site', 'firewall', 'gateway', 'collector', 'rawLog']);

        return view('events.show', [
            'event' => $event,
            'deliveries' => NotificationDelivery::query()->where('event_id', $event->id)->with('profile')->get(),
        ]);
    }
}

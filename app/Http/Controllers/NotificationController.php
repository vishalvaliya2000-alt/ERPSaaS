<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class NotificationController extends Controller
{
    /**
     * List recent notifications scoped to the active tenant and current user.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Notification::class);

        $tenantId = TenantManager::getTenantId();
        $user = $request->user();

        $query = Notification::where('tenant_id', $tenantId)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhereNull('user_id');
            });

        $unreadCount = (int) (clone $query)->where('read', false)->count();
        $notifications = $query->orderBy('read')->latest()->take(25)->get()->map(function ($n) {
            return [
                'id' => $n->public_id ?? $n->id,
                'category' => $n->category,
                'title' => $n->title,
                'message' => $n->message,
                'priority' => $n->priority,
                'read' => (bool) $n->read,
                'action_url' => $n->action_url,
                'created_at_human' => $n->created_at?->diffForHumans(),
            ];
        });

        return response()->json([
            'success' => true,
            'unread_count' => $unreadCount,
            'notifications' => $notifications,
        ]);
    }

    /**
     * Mark a single notification as read.
     */
    public function markRead(Request $request, Notification $notification)
    {
        Gate::authorize('update', $notification);

        if (! $notification->read) {
            $notification->update(['read' => true]);
        }

        if ($request->expectsJson() || $request->wantsJson()) {
            $tenantId = TenantManager::getTenantId();
            $user = $request->user();
            $unreadCount = Notification::where('tenant_id', $tenantId)
                ->where('read', false)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                        ->orWhereNull('user_id');
                })
                ->count();

            return response()->json([
                'success' => true,
                'unread_count' => (int) $unreadCount,
            ]);
        }

        if (! empty($notification->action_url)) {
            return redirect()->to($notification->action_url);
        }

        return back();
    }

    /**
     * Mark all unread notifications visible to the current user as read.
     */
    public function markAllRead(Request $request)
    {
        Gate::authorize('viewAny', Notification::class);

        $tenantId = TenantManager::getTenantId();
        $user = $request->user();

        Notification::where('tenant_id', $tenantId)
            ->where('read', false)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhereNull('user_id');
            })
            ->update(['read' => true]);

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'unread_count' => 0,
            ]);
        }

        return back()->with('success', 'All notifications marked as read.');
    }
}

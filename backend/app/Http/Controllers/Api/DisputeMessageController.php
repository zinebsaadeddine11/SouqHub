<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DisputeMessageController extends Controller
{
    private function disputeFor(Request $request, int $id): object
    {
        $dispute = DB::table('disputes')->join('sub_orders', 'disputes.sub_order_id', '=', 'sub_orders.id')->where('disputes.id', $id)->select('disputes.*', 'sub_orders.seller_id')->first();
        abort_unless($dispute, 404);
        $user = $request->user();
        $shopId = SellerAccess::canManageOrders($user) ? SellerAccess::shopOwnerId($user) : null;
        abort_unless((int) $dispute->buyer_id === (int) $user->id || ($shopId !== null && (int) $dispute->seller_id === $shopId) || in_array($user->role, ['admin', 'moderator'], true), 403);

        return $dispute;
    }

    public function index(Request $request, int $id): JsonResponse
    {
        $this->disputeFor($request, $id);

        return response()->json(DB::table('dispute_messages')->join('users', 'users.id', '=', 'dispute_messages.user_id')->where('dispute_id', $id)->orderBy('dispute_messages.id')->select('dispute_messages.id', 'dispute_messages.user_id', 'users.name as author', 'dispute_messages.body', 'dispute_messages.attachment_name', 'dispute_messages.created_at')->get());
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['body' => 'nullable|string|max:4000|required_without:attachment', 'attachment' => 'nullable|file|max:5120|mimes:pdf,jpg,jpeg,png,webp']);
        $this->disputeFor($request, $id);
        $path = null;
        try {
            if ($request->hasFile('attachment')) {
                $path = $request->file('attachment')->store('disputes', 'local');
                if ($path === false) {
                    throw ValidationException::withMessages(['attachment' => 'The attachment could not be stored.']);
                }
            }
            $message = DB::transaction(function () use ($request, $id, $data, $path): int {
                $dispute = DB::table('disputes')->where('id', $id)->lockForUpdate()->first();
                if (! $dispute || $dispute->status !== 'open') {
                    throw ValidationException::withMessages(['dispute' => 'This dispute is closed.']);
                }

                return DB::table('dispute_messages')->insertGetId(['dispute_id' => $id, 'user_id' => $request->user()->id, 'body' => $data['body'] ?? null, 'attachment_path' => $path, 'attachment_name' => $path ? basename(str_replace('\\', '/', $request->file('attachment')->getClientOriginalName())) : null, 'attachment_mime' => $path ? $request->file('attachment')->getMimeType() : null, 'created_at' => now(), 'updated_at' => now()]);
            }, 3);
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            } throw $exception;
        }

        return response()->json(['id' => $message], 201);
    }

    public function attachment(Request $request, int $id, int $messageId): BinaryFileResponse
    {
        $this->disputeFor($request, $id);
        $message = DB::table('dispute_messages')->where('dispute_id', $id)->where('id', $messageId)->first();
        abort_unless($message && $message->attachment_path && Storage::disk('local')->exists($message->attachment_path), 404);

        return response()->download(Storage::disk('local')->path($message->attachment_path), $message->attachment_name, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }
}

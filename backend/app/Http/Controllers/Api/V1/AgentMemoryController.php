<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentMemory;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** A person's own notes to the assistant: they write them, see them and remove them; nobody else does. */
class AgentMemoryController extends Controller
{
    /** Things that have no place in a note sent to a model: secrets, phone and account numbers, addresses. */
    private const PRIVATE = [
        '/(password|passcode|secret|token|api[ _-]?key|كلمة[ ]?(المرور|السر)|الرقم السري)/iu',
        '/\b(sk|pk|mht)[-_][A-Za-z0-9_-]{8,}/',
        '/[0-9٠-٩](?:[\s-]?[0-9٠-٩]){7,}/u',
        '/[^\s@]+@[^\s@]+\.[^\s@]+/u',
    ];

    public function index(Request $request)
    {
        return ApiResponse::success(['notes' => $this->mine($request)->latest('id')->get()->map(fn (AgentMemory $m) => ['id' => $m->uuid, 'body' => $m->body])]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:280']]);

        foreach (self::PRIVATE as $pattern) {
            if (preg_match($pattern, $data['body']) === 1) {
                return ApiResponse::error('لا تحفظ كلمات مرور أو مفاتيح أو أرقامًا أو عناوين بريد في الملاحظات.', null, 422);
            }
        }

        if ($this->mine($request)->count() >= AgentMemory::LIMIT) {
            return ApiResponse::error('وصلت الحد ('.AgentMemory::LIMIT.'). احذف ملاحظة قديمة.', null, 422);
        }

        $note = AgentMemory::create(['user_id' => $request->user()->id, 'body' => trim($data['body'])]);

        return ApiResponse::created(['note' => ['id' => $note->uuid, 'body' => $note->body]]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $this->mine($request)->where('uuid', $uuid)->firstOrFail()->delete();

        return ApiResponse::success(null);
    }

    private function mine(Request $request)
    {
        return AgentMemory::query()->where('user_id', $request->user()->id);
    }
}

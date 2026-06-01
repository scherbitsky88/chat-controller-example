<?php

namespace App\Http\Controllers;

use App\Events\Chat\MessageSent;
use App\Facades\UserRole;
use App\Http\Resources\ChatMessagesResource;
use App\Http\Resources\ChatResource;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Notifications\NewMessageNotification;
use Illuminate\Http\Request;
use App\Traits\Censor;

class ChatController extends Controller
{
    use Censor;

    public function index()
    {
        $validated = request()->validate([
            'chat_id' => 'required',
        ]);

        $chat = Chat::find($validated['chat_id']);

        if (! $chat) {
            return response()->json([
                'status' => '2',
            ]);
        }

        $chat = Chat::find($validated['chat_id']);
        $canChat = auth()->user()->can('view', $chat);

        if (!$canChat) {
            return response()->json([
                'status' => '2',
            ]);
        }

        $messages = ChatMessage::where('chat_id', $validated['chat_id'])
            ->orderBy('id', 'asc')
            ->get();

        $messages->where('user_id', '!=', auth()->user()->id)
            ->each->update(['is_read' => true]);

        return response()->json([
            'status' => '1',
            'data' => ChatMessagesResource::collection($messages)
        ]);
    }

    public function storeMessage(Request $request)
    {
        $validated = request()->validate([
            'message' => 'required|string|max:1500',
            'chat_id' => 'required|exists:chats,id',
            'flag' => 'required|boolean',
        ]);

        $user = auth()->user();

        $chat = Chat::where('id', $validated['chat_id'])->first();

        $canChat = auth()->user()->can('view', $chat);

        if (!$canChat) {
            return response()->json([
                'status' => '2'
            ]);
        }

        if (!$validated['flag']) {
            $pattern = '/(\+7|8)[\s\-]?\(?9\d{2}\)?[\s\-]?\d{3}[\s\-]?\d{2}[\s\-]?\d{2}|\b9\d{2}[\s\-]?\d{3}[\s\-]?\d{2}[\s\-]?\d{2}\b/';

            if (preg_match($pattern, $validated['message'])) {
                return response()->json([
                    'status' => '3',
                ]);
            }
        }

        $validated['message'] = $this->censor($validated['message']);

        $message = ChatMessage::create([
            'user_id' => $user->id,
            'chat_id' => $validated['chat_id'],
            'message' => $validated['message'],
        ]);

        if (!$message) {
            return response()->json([
                'status' => '2',
                'message' => 'Не удалось сохранить сообщение'
            ]);
        }

        if (UserRole::currentUserRole() === 'client') {
            $chat->initiator->notify(new NewMessageNotification($message, $chat));
        } else {
            $chat->participant->notify(new NewMessageNotification($message, $chat));
        }

        MessageSent::dispatch($user->id, $validated['chat_id'], $validated['message']);

        return response()->json([
            'status' => '1',
            'message' => $validated['message']
        ]);
    }

    public function refreshChat(Request $request)
    {
        $validated = request()->validate([
            'chat_id' => 'required',
        ]);

        $chat = Chat::where('id', $validated['chat_id'])->first();

        if (! $chat) {
            return response()->json([
                'status' => '2',
                'message' => 'Чат не найден',
            ]);
        }

        $canRefreshChat = auth()->user()->can('view', $chat);

        if (!$canRefreshChat) {
            return response()->json([
                'status' => '2',
                'message' => 'Нельзя обновить этот чат'
            ]);
        }

        $newMessages = ChatMessage::where('chat_id', $validated['chat_id'])
            ->where('is_read', false)
            ->where('user_id', '!=', auth()->user()->id)
            ->orderBy('id', 'asc')
            ->get();

        $qty_new_messages = count($newMessages);

        if ($qty_new_messages > 0) {
            $newMessages->each->update(['is_read' => true]);

            return response()->json([
                'status' => '1',
                'data' => $newMessages
            ]);
        } else {
            return response()->json([
                'status' => '3',
                'message' => 'Нет новых сообщений'
            ]);
        }
    }

    public function getChatStatus($chatId)
    {
        $user = auth()->user();
        $chat = Chat::where('id', $chatId)->first();

        if (!$chat) {
            return response()->json([
                'status' => '2',
                'message' => 'Чат не найден',
                'data' => $chatId
            ]);
        }

        $order_status = $chat->response->order->status;

        $response = $chat->response;

        if ($response->status === '1') {
            $response->status = '2';
            $response->save();
        }

        if (UserRole::currentUserRole() === 'client') {
            return response()->json([
                'status' => '1',
                'data' => $order_status,
                'response' => $response->status,
                'participants' => [
                    'initiator_id' => $chat->initiator->id,
                    'initiator_name' => $chat->initiator->name,
                    'receiver_id' => $chat->participant->id,
                    'receiver_name' => $chat->participant->name,
                ]
            ]);
        } else {
            return response()->json([
                'status' => '1',
                'participants' => [
                    'initiator_id' => $chat->initiator->id,
                    'initiator_name' => $chat->initiator->name,
                    'receiver_id' => $chat->participant->id,
                    'receiver_name' => $chat->participant->name,
                ]
            ]);
        }
    }

    public function getAllChats()
    {
        $user = auth()->user();
        $chat_role = 'initiator';

        if (UserRole::isClient()) $chat_role = 'participant';

        $chats = Chat::where($chat_role . '_user_id', $user->id)
            ->orderBy('id', 'desc')
            ->get();

        if (! $chats) {
            return response()->json([
                'status' => '2',
            ]);
        }

        return response()->json([
            'status' => '1',
            'data' => ChatResource::collection($chats)
        ]);
    }
}

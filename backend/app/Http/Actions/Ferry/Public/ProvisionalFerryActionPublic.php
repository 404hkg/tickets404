<?php

namespace HiEvents\Http\Actions\Ferry\Public;

use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class ProvisionalFerryActionPublic extends BaseAction
{
    public function __construct(private readonly ProvisionalFerrySailingService $sailings) {}

    public function show(string $token): Response
    {
        return response()->view('ferry.provisional-action', $this->sailings->actionPage($token));
    }

    public function submit(Request $request, string $token): Response
    {
        $data = Validator::make($request->all(), [
            'target_sailing_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        $this->sailings->performAction($token, isset($data['target_sailing_id']) ? (int) $data['target_sailing_id'] : null);

        return response()->view('ferry.provisional-result', [
            'message' => __('Your ferry selection has been updated.'),
        ]);
    }
}

<?php

namespace HiEvents\Resources\Ferry;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\Resources\BaseResource;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class FerrySailingResource extends BaseResource
{
    public function toArray(Request $request): array
    {
        return [
            ...Arr::except($this->resource, ['price']),
            $this->mergeWhen($this->isPermitted(Permission::VIEW_FINANCIALS), [
                'price' => $this->resource['price'],
            ]),
        ];
    }
}

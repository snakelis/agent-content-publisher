<?php

namespace App\Support\Business;

use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class BusinessException extends RuntimeException
{
    public function __construct(public string $businessCode, string $message, public int $status = 409, public array $meta = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->businessCode, $this->getMessage(), $this->status, meta: $this->meta);
    }
}

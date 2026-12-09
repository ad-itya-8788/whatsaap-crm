<?php

namespace App\Support;

// This credential can only be attached to an internally constructed request.
final readonly class AdminEnquiryApplication
{
    public function __construct(public int $ownerId, public int $keyId) {}
}

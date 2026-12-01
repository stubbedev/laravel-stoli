<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Items;

enum ChannelType: string
{
    case Public = 'public';
    case Private = 'private';
    case Presence = 'presence';
}

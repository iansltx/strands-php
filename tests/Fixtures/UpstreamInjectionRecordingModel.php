<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

final class UpstreamInjectionRecordingModel extends Model
{
    /** @var list<list<Message>> */
    public array $inputs = [];

    public function __construct(private readonly bool $tools)
    {
        parent::__construct();
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $this->inputs[] = $messages;
        yield from $this->tools && count($this->inputs) === 1
            ? Events::toolUse('lookup', 'call', '{}')
            : Events::text('done');
    }
}

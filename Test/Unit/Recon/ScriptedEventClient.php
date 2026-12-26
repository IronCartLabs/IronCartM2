<?php

/**
 * IronCart_Scan — EventClient with a scripted network, for unit tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Recon\EventClient;
use IronCart\Scan\Recon\EventResult;
use IronCart\Scan\Recon\EventSigner;
use LogicException;
use Throwable;

/**
 * Records every request and answers from a list instead of the network.
 */
class ScriptedEventClient extends EventClient
{
    /** @var list<array{url:string,body:string,signature:string,userAgent:string}> */
    public array $requests = [];

    /**
     * @param list<EventResult|Throwable> $answers
     */
    public function __construct(private array $answers = [])
    {
        parent::__construct(new EventSigner());
    }

    protected function post(string $url, string $body, string $signature, string $userAgent): EventResult
    {
        $this->requests[] = compact('url', 'body', 'signature', 'userAgent');
        $answer = array_shift($this->answers) ?? throw new LogicException('unexpected request');

        return $answer instanceof Throwable ? throw $answer : $answer;
    }

    protected function waitBeforeRetry(): void
    {
    }
}

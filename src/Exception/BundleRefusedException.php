<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Exception;

use Hyva\OrderApiBundles\Model\RefusalReason;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\Renderer\Placeholder;

/**
 * A posted bundle refused before the order is saved.
 *
 * The web API answers a LocalizedException with HTTP 400, its message with the
 * placeholders left in, and its parameters. Here the parameters are keyed by
 * the placeholder each fills ("1" fills "%1"), with every value as a string,
 * and carry `outcome` and `reason_code`, so a client can tell this refusal
 * apart without reading the sentence:
 *
 *     {"message": "The bundle \"%1\" names no selections.",
 *      "parameters": {"1": "lighting-trio", "outcome": "bundle_description_refused", "reason_code": "no_selections"}}
 *
 * The exception's own message is the sentence with its values filled in.
 */
class BundleRefusedException extends LocalizedException
{
    public const OUTCOME = 'bundle_description_refused';

    public function __construct(
        private readonly RefusalReason $reason,
        Phrase $phrase,
    ) {
        parent::__construct($phrase);
    }

    public function getReason(): RefusalReason
    {
        return $this->reason;
    }

    /**
     * The values by the placeholder each fills, then `outcome` and `reason_code`.
     *
     * @return array<string, string>
     */
    public function getParameters(): array
    {
        $parameters = [];
        foreach (array_values($this->phrase->getArguments()) as $index => $value) {
            $parameters[(string) ($index + 1)] = (string) $value;
        }
        $parameters['outcome'] = self::OUTCOME;
        $parameters['reason_code'] = $this->reason->value;
        return $parameters;
    }

    /**
     * The sentence with its values filled in, untranslated. Read from the phrase: Magento's renderer takes
     * an integer key as a position from 0, so the parameters above would fill the wrong placeholders.
     */
    public function getLogMessage(): string
    {
        if ($this->logMessage === null) {
            $this->logMessage = (new Placeholder())->render([$this->getRawMessage()], $this->phrase->getArguments());
        }
        return $this->logMessage;
    }
}

<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\OAuth1\OAuth1SigningContext;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use Psr\Http\Message\RequestInterface;

/** Reads and adds the options of one Magento product attribute. It cannot change or delete them. */
final class AdobeAttributeOptionClient
{
    /** Magento scope that holds the Admin label of an option. */
    private const string ADMIN_SCOPE = 'all';

    public function __construct(
        private readonly AdobeProductCommandRequestFactory $requestFactory,
        private readonly ConnectorHttpTransport $transport,
    ) {}

    /** @return array<array-key, string>|null option id => Admin label, null when Magento gave no clear answer */
    public function adminLabels(AdobePaaSRequestContext $context, string $attributeCode): ?array
    {
        return $this->labels($this->adminContext($context), $attributeCode);
    }

    /** @return array<array-key, string>|null option id => label in the store view of the account */
    public function storeLabels(AdobePaaSRequestContext $context, string $attributeCode): ?array
    {
        return $this->labels($context, $attributeCode);
    }

    /** Null means that no answer came, so Magento may or may not have added the option. */
    public function create(AdobePaaSRequestContext $context, string $attributeCode, string $label): ?int
    {
        return $this->send($this->requestFactory->buildPostAttributeOption(
            $this->adminContext($context),
            $attributeCode,
            $label,
            $this->newSigningContext(),
        ))?->statusCode;
    }

    /** @return array<array-key, string>|null */
    private function labels(AdobePaaSRequestContext $context, string $attributeCode): ?array
    {
        $result = $this->send($this->requestFactory->buildGetAttributeOptions(
            $context,
            $attributeCode,
            $this->newSigningContext(),
        ));

        if ($result === null || $result->statusCode !== 200) {
            return null;
        }

        $items = json_decode($result->body, true);

        if (! is_array($items) || ! array_is_list($items)) {
            return null;
        }

        $labels = [];

        foreach ($items as $item) {
            $value = $item['value'] ?? null;
            $label = $item['label'] ?? null;

            if (! is_scalar($value) || ! is_scalar($label)) {
                return null;
            }

            // Magento lists an empty first choice that is not an option.
            if (trim((string) $value) !== '') {
                $labels[(string) $value] = (string) $label;
            }
        }

        return $labels;
    }

    private function adminContext(AdobePaaSRequestContext $context): AdobePaaSRequestContext
    {
        return new AdobePaaSRequestContext($context->baseUrl, self::ADMIN_SCOPE, $context->credentials);
    }

    private function send(RequestInterface $request): ?ConnectorHttpResult
    {
        try {
            return $this->transport->send(new ConnectorOutboundRequest($request, new ConnectorTransportLimits(
                connectTimeoutSeconds: 10.0,
                totalTimeoutSeconds: 30.0,
                maxResponseBodyBytes: 2 * 1024 * 1024,
            )));
        } catch (ConnectorTransportException) {
            return null;
        }
    }

    private function newSigningContext(): OAuth1SigningContext
    {
        return new OAuth1SigningContext(bin2hex(random_bytes(16)), time());
    }
}

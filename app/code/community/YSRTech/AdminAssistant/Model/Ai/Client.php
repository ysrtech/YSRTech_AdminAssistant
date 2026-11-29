<?php
/**
 * The assistant's connection to a language model: chat completions with tools, streamed, through the store's AI
 * Connector (YSRTech_AiConnector), which holds the provider, the key, the models, the store-wide hourly limit and the
 * usage log for every module. The assistant's feature is "adminassistant/chat"; it can have its own model in the
 * connector settings (it has to support tool calling).
 *
 * On top of the connector, the assistant keeps its own limit (Maximum Model Requests Per Hour, counted in its audit
 * log) and records every model turn in that audit log, as before.
 */
class YSRTech_AdminAssistant_Model_Ai_Client
{
    public const FEATURE = 'adminassistant/chat';

    /** Kept for code that reads them; the connector sends to the same addresses */
    public const ENDPOINTS = [
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
        'openai'     => 'https://api.openai.com/v1/chat/completions',
    ];

    /** @var array{provider:string, key:string, model:string, source:string}|null */
    private $_settings;

    /**
     * Replace the HTTP call. For tests, which must never reach a provider.
     *
     * @param callable|null $transport fn(string $url, array $headers, string $body, callable $onChunk): int
     *        feeds the raw response body to $onChunk in pieces and returns the HTTP status
     */
    public function setTransport(?callable $transport): self
    {
        $this->_connector()->setTransport($transport === null ? null
            : static function (string $url, array $headers, ?string $body, ?callable $onChunk) use ($transport): array {
                $chunks = '';
                $status = (int) $transport($url, $headers, (string) $body, $onChunk ?? static function (string $c) use (&$chunks) {
                    $chunks .= $c;
                });

                return ['status' => $status, 'body' => $chunks];
            });

        return $this;
    }

    /**
     * Fix the connection settings rather than reading them. For tests: they are set on the connector for this
     * request only, never saved.
     */
    public function setSettings(?array $settings): self
    {
        $this->_settings = $settings;
        if ($settings !== null) {
            $store = Mage::app()->getStore(Mage_Core_Model_App::ADMIN_STORE_ID);
            $store->setConfig('ysrtech_aiconnector/general/enabled', 1);
            $store->setConfig('ysrtech_aiconnector/general/provider', self::cleanProvider((string) ($settings['provider'] ?? '')));
            $store->setConfig('ysrtech_aiconnector/general/api_key', (string) ($settings['key'] ?? ''));
            $store->setConfig('ysrtech_aiconnector/general/model', self::cleanModel((string) ($settings['model'] ?? '')));
            $store->setConfig('ysrtech_aiconnector/features/models', '');
            Mage::getSingleton('ysrtech_aiconnector/features')->reset();
        }

        return $this;
    }

    /** @return array{provider:string, model:string, source:string} */
    public function settings(): array
    {
        $connector = $this->_connector();

        return [
            'provider' => $connector->provider(),
            'model'    => $connector->model(self::FEATURE),
            'source'   => 'aiconnector',
        ];
    }

    public static function cleanProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));

        return in_array($provider, ['openrouter', 'openai', 'custom'], true) ? $provider : 'openrouter';
    }

    public static function cleanModel(string $model): string
    {
        return YSRTech_AiConnector_Helper_Data::cleanModel($model);
    }

    public function model(): string
    {
        return $this->_connector()->model(self::FEATURE);
    }

    /** Why the assistant cannot answer, in words for the person asking; null when it can. */
    public function unavailable(): ?string
    {
        $h = Mage::helper('ysrtech_adminassistant');
        if (!$h->isEnabled()) {
            return $h->__('The AI Assistant is switched off. It can be turned on under System > Configuration > YSRTech > AI Assistant, after reading what it sends.');
        }

        return $this->_connector()->unavailable(self::FEATURE);
    }

    /** The assistant's own model requests in the last hour (its audit log) */
    public function callsLastHour(): int
    {
        $resource = Mage::getSingleton('core/resource');
        $adapter  = $resource->getConnection('core_read');

        return (int) $adapter->fetchOne(
            $adapter->select()
                ->from($resource->getTableName('ysrtech_adminassistant/audit'), [new Zend_Db_Expr('COUNT(*)')])
                ->where('kind = ?', 'model')
                ->where('created_at >= ?', gmdate('Y-m-d H:i:s', time() - 3600))
        );
    }

    /**
     * One model turn.
     *
     * @param  array<int, array>  $messages In the chat-completions format
     * @param  array<int, array>  $tools    Function definitions; empty for none
     * @param  callable|null      $onText   fn(string $delta), called as the answer streams
     * @return array{text:string, tool_calls:array<int, array{id:string, name:string, arguments:string}>, finish:string, usage:array{prompt:int, completion:int, cost:float|null}, model:string}
     * @throws Mage_Core_Exception With a message fit to show
     */
    public function turn(array $messages, array $tools = [], ?callable $onText = null, array $options = []): array
    {
        $h = Mage::helper('ysrtech_adminassistant');
        if ($reason = $this->unavailable()) {
            Mage::throwException($reason);
        }
        $limit = max(1, (int) $h->getConfig('connection/max_calls_per_hour'));
        if (empty($options['skip_limit']) && $this->callsLastHour() >= $limit) {
            Mage::throwException($h->__('The hourly limit of %d AI requests has been reached. Try again later, or raise the limit in the AI Assistant settings.', $limit));
        }

        $started = microtime(true);
        try {
            $result = $this->_connector()->chat(self::FEATURE, $messages, [
                'max_tokens'  => (int) ($options['max_tokens'] ?? 2000),
                'temperature' => (float) ($options['temperature'] ?? 0.2),
                'tools'       => $tools,
                'tool_choice' => ($options['tool_choice'] ?? 'auto') === 'none' ? 'none' : 'auto',
                // always streamed: the drawer shows the answer as it comes
                'on_text'     => $onText ?? static function (string $delta) {
                },
                'skip_limit'  => !empty($options['skip_limit']),
                'title'       => 'Admin Assistant',
            ]);
        } catch (Mage_Core_Exception $e) {
            $this->_log($started, false, 0, 0, null, $e->getMessage());
            throw $e;
        }
        $this->_log($started, true, $result['usage']['prompt'], $result['usage']['completion'], $result['usage']['cost'], null);

        return $result;
    }

    /**
     * A one-word round trip with no store data, for the settings page.
     *
     * @return array{ok:bool, message:string}
     */
    public function test(): array
    {
        $h = Mage::helper('ysrtech_adminassistant');
        try {
            $reply = $this->turn([['role' => 'user', 'content' => 'Reply with the single word: ready']], [], null,
                ['max_tokens' => 20, 'temperature' => 0, 'skip_limit' => true]);
        } catch (Mage_Core_Exception $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        $names = ['openrouter' => 'OpenRouter', 'openai' => 'OpenAI', 'custom' => $h->__('The custom provider')];

        return ['ok' => true, 'message' => $h->__('%s answered with model %s, using the AI Connector\'s key.',
            $names[$this->_connector()->provider()] ?? 'OpenRouter', $reply['model'])];
    }

    private function _log(float $started, bool $ok, int $in, int $out, ?float $cost, ?string $error): void
    {
        Mage::getSingleton('ysrtech_adminassistant/audit')->model($this->model(), $ok, $in, $out, $cost,
            (int) ((microtime(true) - $started) * 1000), $error);
    }

    /** @return YSRTech_AiConnector_Model_Client */
    private function _connector()
    {
        return Mage::getSingleton('ysrtech_aiconnector/client');
    }
}

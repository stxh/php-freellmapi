<?php
declare(strict_types=1);

namespace Freellmapi\Providers;

/**
 * Platform → base-URL registry. Mirrors the registration table in
 * server/src/providers/index.ts closely enough that every platform present in
 * the seeded catalog resolves to a working adapter. A stored per-key base_url
 * (custom relay) always overrides the map.
 */
final class Registry
{
    /** @var array<string,array{name:string,baseUrl:string,keyless?:bool}> */
    private const PLATFORMS = [
        'aclide' =>       ['name' => 'Aclide', 'baseUrl' => 'https://aclide.com/v1'],
        'agnes' =>        ['name' => 'Agnes AI', 'baseUrl' => 'https://apihub.agnes-ai.com/v1'],
        'aihorde' =>      ['name' => 'AI Horde', 'baseUrl' => 'https://oai.aihorde.net/v1', 'keyless' => true],
        'ainative' =>     ['name' => 'AINative Studio', 'baseUrl' => 'https://api.ainative.studio/api/v1'],
        'aion' =>         ['name' => 'Aion Labs', 'baseUrl' => 'https://api.aionlabs.ai/v1'],
        'airforce' =>     ['name' => 'Api.Airforce', 'baseUrl' => 'https://api.airforce/v1'],
        'aisense' =>      ['name' => 'AI SENSE', 'baseUrl' => '', 'keyless' => true],
        'anyapi' =>       ['name' => 'AnyAPI', 'baseUrl' => 'https://api.anyapi.ai/v1'],
        'apinex' =>       ['name' => 'APINex', 'baseUrl' => 'https://api.apinex.bond/v1'],
        'bai' =>          ['name' => 'B.AI', 'baseUrl' => 'https://api.b.ai/v1'],
        'bazaarlink' =>   ['name' => 'BazaarLink', 'baseUrl' => 'https://bazaarlink.ai/api/v1'],
        'beatapi' =>      ['name' => 'BeatAPI', 'baseUrl' => 'https://api.beatapi.io/v1'],
        'blaze' =>        ['name' => 'BlazeAPI', 'baseUrl' => 'https://api.blazeapi.org/paid/v1'],
        'blockrun' =>     ['name' => 'BlockRun', 'baseUrl' => 'https://api.blockrun.ai/v1'],
        'brave' =>        ['name' => 'Brave Search', 'baseUrl' => ''],
        'cartesia' =>     ['name' => 'Cartesia', 'baseUrl' => 'https://api.cartesia.ai'],
        'cerebras' =>     ['name' => 'Cerebras', 'baseUrl' => 'https://api.cerebras.ai/v1'],
        'cheapllm' =>     ['name' => 'cheapllm.shop', 'baseUrl' => 'https://cheapllm.shop/v1'],
        'classifierdev' =>['name' => 'classifier.dev', 'baseUrl' => '', 'keyless' => true],
        'clod' =>         ['name' => 'CLōD', 'baseUrl' => 'https://api.clod.io/v1'],
        'cloudflare' =>   ['name' => 'Cloudflare Workers AI', 'baseUrl' => 'https://api.cloudflare.com/client/v4/accounts/{account}/ai/v1'],
        'cohere' =>       ['name' => 'Cohere', 'baseUrl' => 'https://api.cohere.ai/compatibility/v1'],
        'custom' =>       ['name' => 'Custom', 'baseUrl' => ''],
        'dreamprompting' =>['name' => 'DreamPrompting', 'baseUrl' => 'https://dreamprompting.com/api/v1'],
        'electronhub' =>  ['name' => 'ElectronHub', 'baseUrl' => 'https://api.electronhub.ai/v1'],
        'exa' =>          ['name' => 'Exa', 'baseUrl' => ''],
        'experiential' => ['name' => 'Experiential Labs', 'baseUrl' => 'https://api.experientiallabs.ai/v1'],
        'firecrawl' =>    ['name' => 'Firecrawl', 'baseUrl' => ''],
        'freeai' =>       ['name' => 'Free.ai', 'baseUrl' => 'https://free.ai/api/'],
        'freeinference' =>['name' => 'FreeInference', 'baseUrl' => 'https://freeinference.org/v1'],
        'freemodel' =>    ['name' => 'FreeModel', 'baseUrl' => 'https://freemodel.in/v1'],
        'gizmo' =>        ['name' => 'Gizmo', 'baseUrl' => 'https://api.gizmoplatforms.com/api/v1'],
        'google' =>       ['name' => 'Google AI Studio', 'baseUrl' => 'https://generativelanguage.googleapis.com/v1beta/openai'],
        'groq' =>         ['name' => 'Groq', 'baseUrl' => 'https://api.groq.com/openai/v1'],
        'halx' =>         ['name' => 'HAL-X', 'baseUrl' => '', 'keyless' => true],
        'huggingface' =>  ['name' => 'HuggingFace Router', 'baseUrl' => 'https://router.huggingface.co/v1'],
        'inferbase' =>    ['name' => 'Inferbase', 'baseUrl' => 'https://api.inferbase.ai/v1'],
        'iteracompute' => ['name' => 'IteraCompute', 'baseUrl' => 'https://api.iteracompute.com/v1'],
        'jamai' =>        ['name' => 'JamaiBase', 'baseUrl' => 'https://api.jamaibase.com/api/v1'],
        'keenable' =>     ['name' => 'Keenable', 'baseUrl' => '', 'keyless' => true],
        'kenari' =>       ['name' => 'Kenari', 'baseUrl' => 'https://kenari.id/v1'],
        'kilo' =>         ['name' => 'Kilo Gateway', 'baseUrl' => 'https://api.kilo.ai/api/gateway/v1', 'keyless' => true],
        'kiosapi' =>      ['name' => 'KiosAPI', 'baseUrl' => 'https://api.kiosapi.id/v1'],
        'linkup' =>       ['name' => 'Linkup', 'baseUrl' => ''],
        'llm7' =>         ['name' => 'LLM7', 'baseUrl' => 'https://api.llm7.io/v1'],
        'llmkiwi' =>      ['name' => 'LLM.kiwi', 'baseUrl' => 'https://api.llm.kiwi/v1'],
        'llmtr' =>        ['name' => 'LLMTR', 'baseUrl' => 'https://llmtr.com/v1'],
        'logfare' =>      ['name' => 'Logfare', 'baseUrl' => 'https://logfare.ai/v1'],
        'longcat' =>      ['name' => 'LongCat', 'baseUrl' => 'https://api.longcat.chat/openai/v1'],
        'lucidity' =>     ['name' => 'Lucidity Composite', 'baseUrl' => 'https://composite.lucidity.sh/v1'],
        'meldport' =>     ['name' => 'Meldport', 'baseUrl' => 'https://api.meldport.com/v1'],
        'mistral' =>      ['name' => 'Mistral', 'baseUrl' => 'https://api.mistral.ai/v1'],
        'modelscope' =>   ['name' => 'ModelScope', 'baseUrl' => 'https://api-inference.modelscope.cn/v1'],
        'moondream' =>    ['name' => 'Moondream', 'baseUrl' => 'https://api.moondream.ai/v1'],
        'nabh' =>         ['name' => 'nabh.cloud', 'baseUrl' => 'https://api.nabh.cloud/v1'],
        'nara' =>         ['name' => 'NaraRouter', 'baseUrl' => 'https://router.bynara.id/v1'],
        'navy' =>         ['name' => 'NavyAI', 'baseUrl' => 'https://api.navy/v1'],
        'novai' =>        ['name' => 'NovAI', 'baseUrl' => 'https://aiapi-pro.com/v1'],
        'nutrient' =>     ['name' => 'Nutrient', 'baseUrl' => 'https://api.nutrient.io/ai/v1'],
        'nvidia' =>       ['name' => 'NVIDIA NIM', 'baseUrl' => 'https://integrate.api.nvidia.com/v1'],
        'ollama' =>       ['name' => 'Ollama Cloud', 'baseUrl' => 'https://ollama.com/v1'],
        'onomeo' =>       ['name' => 'onomeo', 'baseUrl' => 'https://onomeo.com/v1'],
        'opencode' =>     ['name' => 'OpenCode Zen', 'baseUrl' => 'https://opencode.ai/zen/v1'],
        'openrouter' =>   ['name' => 'OpenRouter', 'baseUrl' => 'https://openrouter.ai/api/v1'],
        'orcarouter' =>   ['name' => 'OrcaRouter', 'baseUrl' => 'https://api.orcarouter.ai/v1'],
        'outcrawl' =>     ['name' => 'Outcrawl', 'baseUrl' => ''],
        'ovh' =>          ['name' => 'OVH AI Endpoints', 'baseUrl' => 'https://oai.endpoints.kepler.ai.cloud.ovh.net/v1', 'keyless' => true],
        'parallel' =>     ['name' => 'Parallel', 'baseUrl' => ''],
        'plugsky' =>      ['name' => 'Plugsky', 'baseUrl' => 'https://plugsky.com/v1'],
        'pollinations' => ['name' => 'Pollinations', 'baseUrl' => 'https://gen.pollinations.ai/v1'],
        'powertokens' =>  ['name' => 'PowerTokens', 'baseUrl' => 'https://api.powertokens.ai/v1'],
        'puter' =>        ['name' => 'Puter', 'baseUrl' => 'https://api.puter.com'],
        'qianfan' =>      ['name' => 'Baidu Qianfan', 'baseUrl' => 'https://qianfan.baidubce.com/v2'],
        'radeon' =>       ['name' => 'AMD Radeon Cloud', 'baseUrl' => 'https://developer.amd.com.cn/radeon/api/v1'],
        'reka' =>         ['name' => 'Reka', 'baseUrl' => 'https://api.reka.ai/v1'],
        'requesty' =>     ['name' => 'Requesty', 'baseUrl' => 'https://router.requesty.ai/v1'],
        'rime' =>         ['name' => 'Rime', 'baseUrl' => ''],
        'router9' =>      ['name' => 'Router9', 'baseUrl' => 'https://api.router9.com/v1'],
        'routeway' =>     ['name' => 'Routeway', 'baseUrl' => 'https://api.routeway.ai/v1'],
        'sail' =>         ['name' => 'Sail Research', 'baseUrl' => 'https://api.sailresearch.com/v1'],
        'sambanova' =>    ['name' => 'SambaNova', 'baseUrl' => 'https://api.sambanova.ai/v1'],
        'sealion' =>      ['name' => 'SEA-LION', 'baseUrl' => 'https://api.sea-lion.ai/v1'],
        'septor' =>       ['name' => 'Septor Labs', 'baseUrl' => 'https://api.septorlabs.com/v1'],
        'serpsearch' =>   ['name' => 'SerpSearch', 'baseUrl' => ''],
        'siliconflow' =>  ['name' => 'SiliconFlow', 'baseUrl' => 'https://api.siliconflow.com/v1'],
        'silvr' =>        ['name' => 'SilvR AI', 'baseUrl' => 'https://api.silvrai.net/v1'],
        'simplellm' =>    ['name' => 'SimpleLLM', 'baseUrl' => 'https://api.simplellm.eu/v1'],
        'speechflow' =>   ['name' => 'SpeechFlow', 'baseUrl' => ''],
        'speka' =>        ['name' => 'Speka', 'baseUrl' => 'https://speka.me/v1'],
        'tanod' =>        ['name' => 'Tanod', 'baseUrl' => 'https://tanod.dev/v1/', 'keyless' => true],
        'tavily' =>       ['name' => 'Tavily', 'baseUrl' => ''],
        'tinyfish' =>     ['name' => 'Tinyfish', 'baseUrl' => ''],
        'tokenreply' =>   ['name' => 'TokenReply', 'baseUrl' => 'https://api.tokenreply.com/v1'],
        'typecast' =>     ['name' => 'Typecast', 'baseUrl' => 'https://api.typecast.ai/v1'],
        'typhoon' =>      ['name' => 'Typhoon', 'baseUrl' => 'https://api.opentyphoon.ai/v1'],
        'unorouter' =>    ['name' => 'UnoRouter', 'baseUrl' => 'https://api.unorouter.com/v1'],
        'varosity' =>     ['name' => 'Varosity', 'baseUrl' => 'https://varosity.ai/api'],
        'volcengine' =>   ['name' => 'Volcengine Ark', 'baseUrl' => 'https://ark.cn-beijing.volces.com/api/v3'],
        'waterfall' =>    ['name' => 'Waterfall', 'baseUrl' => 'https://api.getwaterfall.org/v1'],
        'xfyun' =>        ['name' => 'iFlytek Spark', 'baseUrl' => 'https://spark-api-open.xf-yun.com/v1'],
        'xkiro' =>        ['name' => 'xKiro', 'baseUrl' => 'https://api.xkiro.com/v1'],
        'zhipu' =>        ['name' => 'Zhipu AI', 'baseUrl' => 'https://open.bigmodel.cn/api/paas/v4'],
        'zro' =>          ['name' => 'Zro (MoonMath.ai)', 'baseUrl' => 'https://zro.moonmath.ai/v1'],
    ];

    public static function isSupported(string $platform): bool
    {
        return isset(self::PLATFORMS[$platform]);
    }

    public static function isKeyless(string $platform): bool
    {
        return (self::PLATFORMS[$platform]['keyless'] ?? false) === true;
    }

    public static function baseUrl(string $platform): ?string
    {
        $url = self::PLATFORMS[$platform]['baseUrl'] ?? null;
        return ($url === null || $url === '') ? null : $url;
    }

    public static function displayName(string $platform): string
    {
        return self::PLATFORMS[$platform]['name'] ?? ucfirst($platform);
    }

    /** @return array<string,array{name:string,baseUrl:string,keyless:bool}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::PLATFORMS as $platform => $meta) {
            if ($platform === 'custom') {
                continue;
            }
            $out[$platform] = [
                'name' => $meta['name'],
                'baseUrl' => $meta['baseUrl'],
                'keyless' => (bool) ($meta['keyless'] ?? false),
            ];
        }
        return $out;
    }

    /**
     * Build the provider for a platform. A stored per-key base_url (custom relay)
     * always wins. Returns null when neither the registry nor a base_url exists.
     */
    public static function providerFor(string $platform, ?string $keyBaseUrl = null): ?BaseProvider
    {
        if ($platform === 'cloudflare' && ($keyBaseUrl === null || $keyBaseUrl === '')) {
            return new CloudflareProvider(self::displayName($platform));
        }

        $baseUrl = ($keyBaseUrl !== null && $keyBaseUrl !== '')
            ? rtrim($keyBaseUrl, '/')
            : self::baseUrl($platform);
        if ($baseUrl === null || $baseUrl === '') {
            return null;
        }
        $name = self::displayName($platform);
        $keyless = self::isKeyless($platform);
        return new OpenAICompatProvider($platform, $name, $baseUrl, 60_000, $keyless);
    }
}

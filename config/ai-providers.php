<?php

// Official preset documentation checked on 2026-11-13. Keys are workspace-owned.
return [
    'deepseek' => [
        // https://api-docs.deepseek.com/guides/json_mode/
        // https://api-docs.deepseek.com/api/list-models/ (text output, no embedding API)
        'name' => 'DeepSeek', 'base_url' => 'https://api.deepseek.com',
        'json_mode' => true, 'embeddings' => false, 'embedding_models' => [],
        'default_models' => [
            'text' => 'deepseek-chat',
            'vision' => null,
            'image' => null,
            'embedding' => null,
            'visibility' => null,
        ],
    ],
    'dashscope' => [
        // https://help.aliyun.com/zh/model-studio/qwen-structured-output
        // https://help.aliyun.com/en/model-studio/embedding-interfaces-compatible-with-openai
        // Shared Beijing URL still works; workspace-specific URLs can also be entered.
        // v3/v4 support dimensions=1024.
        'name' => '阿里云百炼', 'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
        'alternate_base_urls' => [
            'https://dashscope-intl.aliyuncs.com/compatible-mode/v1',
        ],
        'json_mode' => true, 'embeddings' => true,
        'embedding_models' => ['qwen3.7-text-embedding', 'qwen3.7-text-embedding-flash', 'text-embedding-v4', 'text-embedding-v3'],
        'default_embedding_model' => 'qwen3.7-text-embedding',
        'default_models' => [
            'text' => 'qwen3.7-plus',
            'vision' => 'qwen3.7-plus',
            'image' => 'qwen-image-3.0-pro',
            'embedding' => 'qwen3.7-text-embedding',
            'visibility' => 'qwen3.7-plus',
        ],
    ],
    'dashscope_token_plan' => [
        // Token Plan / Coding Plan subscriptions use dedicated prefixed keys and isolated endpoints.
        'name' => '阿里云百炼（Token Plan）',
        'base_url' => 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
        'candidate_base_urls' => [
            'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'https://coding.dashscope.aliyuncs.com/v1',
            'https://token-plan.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1',
            'https://coding-intl.dashscope.aliyuncs.com/v1',
        ],
        'key_prefixes' => [implode('-', ['sk', 'sp', ''])],
        'json_mode' => true, 'embeddings' => false, 'embedding_models' => [],
        'default_models' => [
            'text' => 'qwen3.7-plus',
            'vision' => 'qwen3.7-plus',
            'image' => 'wan2.7-image-pro',
            'embedding' => null,
            'visibility' => null,
        ],
    ],
    'volces' => [
        // https://docs.volcengine.com/docs/ark/structured-output-beta?lang=en
        // https://docs.volcengine.com/docs/ark/multimodal-vectorization-api?lang=zh
        // Different embedding payload; test the chosen model/endpoint ID at 1024 dimensions.
        'name' => '火山方舟（豆包）', 'base_url' => 'https://ark.cn-beijing.volces.com/api/v3',
        'json_mode' => true, 'embeddings' => true, 'embedding_models' => [],
        'embedding_protocol' => 'ark_multimodal',
        'default_models' => [
            'text' => 'doubao-seed-2-0-lite-260428',
            'vision' => 'doubao-seed-2-0-lite-260428',
            'image' => 'doubao-seedream-3-0-t2i-250415',
            'embedding' => 'doubao-embedding-vision-251215',
            'visibility' => 'doubao-seed-2-0-lite-260428',
        ],
    ],
    'moonshot' => [
        // https://platform.kimi.com/docs/guide/use-json-mode-feature-of-kimi-api.md
        // https://platform.kimi.com/docs/llms.txt (no embedding API in official catalog)
        'name' => 'Moonshot（Kimi）', 'base_url' => 'https://api.moonshot.cn/v1',
        'json_mode' => true, 'embeddings' => false, 'embedding_models' => [],
        'default_models' => [
            'text' => 'moonshot-v1-auto',
            'vision' => 'moonshot-v1-8k-vision-preview',
            'image' => null,
            'embedding' => null,
            'visibility' => null,
        ],
    ],
    'bigmodel' => [
        // https://docs.bigmodel.cn/cn/guide/capabilities/struct-output
        // https://docs.bigmodel.cn/cn/guide/models/embedding/embedding-3
        'name' => '智谱', 'base_url' => 'https://open.bigmodel.cn/api/paas/v4',
        'json_mode' => true, 'embeddings' => true, 'embedding_models' => ['embedding-3'],
        'default_embedding_model' => 'embedding-3',
        'default_models' => [
            'text' => 'glm-4-plus',
            'vision' => 'glm-4v-plus',
            'image' => 'cogview-4',
            'embedding' => 'embedding-3',
            'visibility' => null,
        ],
    ],
    'openai' => [
        // https://developers.openai.com/api/docs/guides/structured-outputs
        // https://developers.openai.com/api/reference/resources/embeddings/methods/create
        'name' => 'OpenAI', 'base_url' => 'https://api.openai.com/v1',
        'json_mode' => true, 'embeddings' => true,
        'embedding_models' => ['text-embedding-3-small', 'text-embedding-3-large'],
        'default_embedding_model' => 'text-embedding-3-small',
        'default_models' => [
            'text' => 'gpt-4.1-mini',
            'vision' => 'gpt-4.1-mini',
            'image' => 'gpt-image-1',
            'embedding' => 'text-embedding-3-small',
            'visibility' => 'gpt-4.1-mini',
        ],
    ],
    'custom' => [
        // Compatibility is tested against the supplied endpoint, not assumed.
        'name' => '自定义 OpenAI 兼容地址', 'base_url' => '',
        'json_mode' => false, 'embeddings' => true, 'embedding_models' => [],
        'default_models' => [
            'text' => null,
            'vision' => null,
            'image' => null,
            'embedding' => null,
            'visibility' => null,
        ],
    ],
];

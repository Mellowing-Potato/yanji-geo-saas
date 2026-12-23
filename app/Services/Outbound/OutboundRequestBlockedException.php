<?php

/**
 * Derived from GEOFlow (Apache-2.0), Copyright 2026 Yao Jingang.
 * Modified by Yanji contributors for outbound request validation and transport.
 * Upstream: app/Services/Outbound/OutboundRequestBlockedException.php (v2.3.0).
 * See NOTICE and licenses/ported-files.json for provenance.
 */

namespace App\Services\Outbound;

use RuntimeException;

final class OutboundRequestBlockedException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        public readonly bool $proxyFakeIp = false,
        public readonly ?string $proxyFakeIpCnameHost = null,
    ) {
        parent::__construct('Outbound request blocked by security policy.');
    }

    public function proxyFakeIpHint(): string
    {
        return '检测到该域名被本机代理 DNS 解析为虚拟 Fake-IP（198.18.x.x / fdfe:dcba:9876::），已被出站安全检查拦截。请在代理软件中关闭 TUN 模式，或将该模型域名（如 *.aliyuncs.com、*.volces.com、*.deepseek.com 等）加入 Fake-IP 过滤/直连列表后重试。'.$this->proxyFakeIpCnameSuffix();
    }

    public function proxyFakeIpWebHint(): string
    {
        return '检测到该域名被本机代理 DNS 解析为虚拟 Fake-IP（198.18.x.x / fdfe:dcba:9876::），已被出站安全检查拦截。请在代理软件中关闭 TUN 模式，或将该网站域名加入 Fake-IP 过滤/直连列表后重试。'.$this->proxyFakeIpCnameSuffix();
    }

    private function proxyFakeIpCnameSuffix(): string
    {
        $cname = is_string($this->proxyFakeIpCnameHost) ? trim($this->proxyFakeIpCnameHost) : '';
        if ($cname === '') {
            return '';
        }

        return '（该域名 CNAME 指向 '.$cname.'，请一并把该上游域名加入 Fake-IP 过滤/直连列表。）';
    }
}

<?php

declare(strict_types=1);

namespace Exp\NaviiData;

final class DetailPage
{
    /**
     * ナビイは存在しない施設でもエラー画面を HTTP 200 で返す。
     * 保存済みの正しい HTML をエラー画面で上書きしないよう、保存前に必ず判定する。
     *
     * @return 'ok'|'missing'|'invalid' invalid はメンテナンス画面など想定外のページ
     */
    public static function classify(string $html): string
    {
        if (str_contains($html, '正式名称')) {
            return 'ok';
        }
        return str_contains($html, '(E-0109)') ? 'missing' : 'invalid';
    }
}

<?php
declare(strict_types=1);

/**
 * Reusable Ember Pagination Helper for PRISM (LIMIT / OFFSET + URL Query Preservation).
 */

function paginate_params(int $totalRows, int $perPage = 15, string $pageParam = 'page'): array
{
    $totalRows = max(0, $totalRows);
    $perPage = max(1, $perPage);
    $totalPages = max(1, (int)ceil($totalRows / $perPage));

    $rawPage = isset($_GET[$pageParam]) ? (int)$_GET[$pageParam] : 1;
    $page = max(1, min($totalPages, $rawPage));
    $offset = ($page - 1) * $perPage;
    $from = $totalRows > 0 ? ($offset + 1) : 0;
    $to = $totalRows > 0 ? min($totalRows, $offset + $perPage) : 0;

    return [
        'total_rows' => $totalRows,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
        'page' => $page,
        'offset' => $offset,
        'limit' => $perPage,
        'from' => $from,
        'to' => $to,
        'page_param' => $pageParam,
    ];
}

function paginate_slice(array $items, int $perPage = 15, string $pageParam = 'page'): array
{
    $meta = paginate_params(count($items), $perPage, $pageParam);
    return [
        'items' => array_slice($items, $meta['offset'], $meta['limit']),
        'meta' => $meta,
    ];
}

function pagination_build_url(int $targetPage, string $pageParam = 'page', string $anchor = ''): string
{
    $query = $_GET;
    if ($targetPage <= 1) {
        unset($query[$pageParam]);
    } else {
        $query[$pageParam] = $targetPage;
    }

    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ($_SERVER['PHP_SELF'] ?? '')), PHP_URL_PATH) ?: '';
    $qs = http_build_query($query);
    $hash = $anchor !== '' ? ('#' . ltrim($anchor, '#')) : '';
    return $path . ($qs !== '' ? '?' . $qs : '') . $hash;
}

function render_pagination(array $meta, string $anchor = '', string $unitLabel = 'mục'): string
{
    $totalRows = (int)($meta['total_rows'] ?? 0);
    if ($totalRows <= 0) {
        return '';
    }

    $page = (int)$meta['page'];
    $totalPages = (int)$meta['total_pages'];
    $from = (int)$meta['from'];
    $to = (int)$meta['to'];
    $pageParam = (string)($meta['page_param'] ?? 'page');

    $summary = sprintf(
        'Hiển thị <strong class="mono-num">%s–%s</strong> trên tổng <strong class="mono-num">%s</strong> %s',
        number_format($from, 0, ',', '.'),
        number_format($to, 0, ',', '.'),
        number_format($totalRows, 0, ',', '.'),
        e($unitLabel)
    );

    // Build smart page list with ellipsis (e.g. 1 … 4 5 6 … 25)
    $pages = [];
    if ($totalPages <= 7) {
        for ($i = 1; $i <= $totalPages; $i++) {
            $pages[] = $i;
        }
    } else {
        $pages[] = 1;
        $start = max(2, $page - 1);
        $end = min($totalPages - 1, $page + 1);
        if ($page <= 3) {
            $start = 2;
            $end = 4;
        } elseif ($page >= $totalPages - 2) {
            $start = $totalPages - 3;
            $end = $totalPages - 1;
        }
        if ($start > 2) {
            $pages[] = 'ellipsis';
        }
        for ($i = $start; $i <= $end; $i++) {
            $pages[] = $i;
        }
        if ($end < $totalPages - 1) {
            $pages[] = 'ellipsis';
        }
        $pages[] = $totalPages;
    }

    $html = '<nav class="prism-pagination" aria-label="Phân trang">';
    $html .= '<div class="pagination-info">' . $summary . '</div>';

    if ($totalPages > 1) {
        $html .= '<div class="pagination-controls">';

        if ($page > 1) {
            $prevUrl = e(pagination_build_url($page - 1, $pageParam, $anchor));
            $html .= '<a class="page-btn page-nav" href="' . $prevUrl . '">← Trước</a>';
        } else {
            $html .= '<span class="page-btn page-nav is-disabled" aria-disabled="true">← Trước</span>';
        }

        foreach ($pages as $p) {
            if ($p === 'ellipsis') {
                $html .= '<span class="page-ellipsis" aria-hidden="true">…</span>';
            } elseif ((int)$p === $page) {
                $html .= '<span class="page-btn is-active mono-num" aria-current="page">' . (int)$p . '</span>';
            } else {
                $pUrl = e(pagination_build_url((int)$p, $pageParam, $anchor));
                $html .= '<a class="page-btn mono-num" href="' . $pUrl . '">' . (int)$p . '</a>';
            }
        }

        if ($page < $totalPages) {
            $nextUrl = e(pagination_build_url($page + 1, $pageParam, $anchor));
            $html .= '<a class="page-btn page-nav" href="' . $nextUrl . '">Sau →</a>';
        } else {
            $html .= '<span class="page-btn page-nav is-disabled" aria-disabled="true">Sau →</span>';
        }

        $html .= '</div>';
    }

    $html .= '</nav>';
    return $html;
}

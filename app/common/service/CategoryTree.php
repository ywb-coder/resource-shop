<?php
namespace app\common\service;

use app\common\model\Category;

/**
 * 分类支持多级：顶级分类（parent_id=0）→ 类型 → 子类型（可继续往下加）。
 * 选中任一分类时连同其全部子孙分类一起算，计数按祖先链归组。
 */
class CategoryTree
{
    private static ?array $all = null;

    /** 全部分类 [id => row]，请求内缓存 */
    private static function all(): array
    {
        return self::$all ??= array_column(Category::order('sort', 'asc')->order('id', 'asc')->select()->toArray(), null, 'id');
    }

    /** 这个分类加上它的全部子孙分类 ID */
    public static function ids(int $id): array
    {
        $ids   = [$id];
        $queue = [$id];
        while ($queue) {
            $pid = array_shift($queue);
            foreach (self::all() as $c) {
                if ((int) $c['parent_id'] === $pid) {
                    $cid = (int) $c['id'];
                    if (!in_array($cid, $ids, true)) {
                        $ids[] = $cid;
                        $queue[] = $cid;
                    }
                }
            }
        }
        return $ids;
    }

    /** 所属顶级分类 ID（逐级上溯到 parent_id=0） */
    public static function topId(int $id): int
    {
        $all = self::all();
        $cur = $all[$id] ?? null;
        while ($cur && (int) $cur['parent_id'] > 0) {
            $id  = (int) $cur['parent_id'];
            $cur = $all[$id] ?? null;
        }
        return $id;
    }

    /** 直接父分类 ID，顶级分类返回 0 */
    public static function parentId(int $id): int
    {
        $c = self::all()[$id] ?? null;
        return $c ? (int) $c['parent_id'] : 0;
    }

    /** 上级分类名，顶级分类返回空串 */
    public static function parentName(int $id): string
    {
        $all = self::all();
        $c   = $all[$id] ?? null;
        if (!$c || (int) $c['parent_id'] <= 0) return '';
        return (string) ($all[(int) $c['parent_id']]['name'] ?? '');
    }
}

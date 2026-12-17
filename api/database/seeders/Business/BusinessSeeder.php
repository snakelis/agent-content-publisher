<?php

namespace Database\Seeders\Business;

use App\Models\Business\Experience;
use App\Models\Menu;
use App\Models\Permission;
use App\Models\Role;
use App\Support\Business\PublisherRoutes;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/** 业务项目维护；只补齐业务默认数据，不覆盖用户配置。 */
class BusinessSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = array_values(array_unique(array_column(PublisherRoutes::definitions(), 3)));
        $permissions[] = 'business.article.publish';
        foreach (array_unique($permissions) as $name) {
            [$module, $resource, $action] = explode('.', $name);
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['title' => $name, 'module_code' => $module, 'module_title' => '内容工作台', 'resource_code' => $resource, 'resource_title' => $resource, 'action_code' => $action, 'action_title' => $action, 'is_enabled' => true, 'is_system' => false]);
        }
        $admin = Role::where('name', 'super-admin')->where('guard_name', 'web')->first();
        $admin?->givePermissionTo(Permission::whereIn('name', $permissions)->get());
        foreach ([['BusinessArticleList', '文章', 'articles', 'business.article.view'], ['BusinessAccount', '账号', 'accounts', 'business.account.view'], ['BusinessOperations', '运维', 'operations', 'business.connection.view'], ['BusinessProcess', '系统流程', 'process', 'business.process.view']] as $i => [$name, $title, $path, $permission]) {
            Menu::firstOrCreate(['name' => $name], ['parent_id' => null, 'title' => $title, 'path' => '/business/'.$path, 'component' => $name, 'icon' => 'AppstoreOutlined', 'permission_name' => $permission, 'sort' => $i, 'is_visible' => true, 'is_enabled' => true]);
        }
        Experience::firstOrCreate(['id' => 1], ['content' => '请记录通用接入经验，不写入密钥或账号私有资料。', 'source' => 'system']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}

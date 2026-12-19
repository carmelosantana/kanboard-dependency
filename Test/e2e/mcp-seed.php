<?php
// Fixture for mcp.sh: a project, a private project, four tasks and people of every role. Prints JSON.
require '/var/www/app/app/common.php';

$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$task = fn (int $project, string $title): int => (int) $container['taskCreationModel']->create(['project_id' => $project, 'title' => $title]);
$project = (int) $container['projectModel']->create(['name' => 'Build']);
$private = (int) $container['projectModel']->create(['name' => 'Private']);
$out = [
    'project' => $project,
    'a' => $task($project, 'Design'),
    'b' => $task($project, 'Ship'),
    'c' => $task($project, 'Announce'),
    'hidden' => $task($private, 'Secret merger'),
    'blocked_by' => (int) $container['linkModel']->getByLabel('is blocked by')['id'],
    'users' => [],
    'tokens' => [],
];
$container['taskLinkModel']->create($out['c'], $out['hidden'], $out['blocked_by']);
foreach (['member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => ''] as $name => $role) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password]);
    if ($role !== '') {
        $container['projectUserRoleModel']->addUser($project, $id, $role);
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'member:' . $tokens->issue($out['users']['member']['id'], 'read', 'read', null)['token'];
echo json_encode($out);

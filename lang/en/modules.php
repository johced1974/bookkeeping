<?php
// Modules per company (Bookkeeping, Invoicing), switched by the super admin.
return [
    'module.bookkeeping' => 'Bookkeeping', 'module.invoicing' => 'Invoicing', 'admin.modules' => 'Modules',
    'module.off' => 'The {module} module is not enabled for this company.',
    'module.turn_on' => 'Enable {module}', 'module.turn_off' => 'Turn off {module}',
    'module.confirm_off' => 'Turn off {module}? The menu is hidden for the company. No data is deleted, and everything returns if you enable the module again.',
    'module.saved' => '{module} is now {state} for {company}.', 'module.on_state' => 'enabled', 'module.off_state' => 'turned off',
    'audit.action.module_bookkeeping_on' => 'Bookkeeping enabled', 'audit.action.module_bookkeeping_off' => 'Bookkeeping turned off',
    'audit.action.module_invoicing_on' => 'Invoicing enabled', 'audit.action.module_invoicing_off' => 'Invoicing turned off',
];

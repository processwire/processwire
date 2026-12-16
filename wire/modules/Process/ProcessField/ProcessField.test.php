<?php namespace ProcessWire;

/** Tests the field administration boundary and legacy field configuration portability. */
class WireTest_ProcessField extends WireTest {
	public function execute() {
		$this->testUncheckedConfigCheckbox();
		$this->testImportNewFieldClass();
		$wire = $this->wire();
		$previousUser = $wire->user;
		$superuser = $wire->users->get($wire->config->superUserPageID);
		$name = uniqid('wiretest_field_admin_');
		$role = $user = $permission = $module = null;
		$createdPermission = false;
		$previousPost = $wire->input->post->getArray();
		$previousHeadline = $wire->processHeadline;
		$hook = null;
		try {
			$wire->users->setCurrentUser($superuser);
			$field = $wire->wire(new Field());
			$field->type = $wire->fieldtypes->get('FieldtypePage');
			$field->name = $name;
			$field->label = 'Original label';
			$field->findPagesCode = 'legacy-synthetic-setting';
			$export = $field->getExportData();
			$this->check('field exports omit the retired legacy setting', false, array_key_exists('findPagesCode', $export));
			$this->check('export does not remove the existing stored setting', 'legacy-synthetic-setting', $field->getTableData()['data']['findPagesCode']);
			$changes = $field->setImportData(array('label' => 'Updated label', 'findPagesCode' => 'replacement-synthetic-setting'));
			$this->check('normal field imports still update labels', 'Updated label', $field->label);
			$this->check('normal field changes remain in the preview', true, isset($changes['label']));
			$this->check('legacy setting is absent from the import preview', false, isset($changes['findPagesCode']));
			$this->check('import preserves an existing legacy setting', 'legacy-synthetic-setting', $field->findPagesCode);
			$fresh = $wire->wire(new Field());
			$fresh->type = $field->type;
			$fresh->name = $name . '_fresh';
			$fresh->setImportData(array('findPagesCode' => 'synthetic-setting'));
			$this->check('imports cannot introduce the setting on a new field', true, empty($fresh->findPagesCode));
			$field->setImportData(array('findPagesCode' => ''));
			$this->check('imports cannot silently clear an existing legacy setting', 'legacy-synthetic-setting', $field->findPagesCode);

			$permission = $wire->permissions->get('field-admin');
			if(!$permission->id) {
				$permission = $wire->permissions->add('field-admin');
				$createdPermission = true;
			}
			$role = $wire->roles->add($name);
			$role->addPermission('page-view');
			$role->addPermission($permission);
			$role->save();
			$user = $wire->users->add($name);
			$user->addRole($role);
			$user->save();
			$this->check('test account holds the former delegated permission', true, $user->hasPermission('field-admin'));
			$this->check('field administration declares no delegated permission', '', ProcessField::getModuleInfo()['permission']);
			$module = $wire->wire(new ProcessField());
			$module->init();
			$hook = $module->addHookBefore('breadcrumb', function($event) { $event->replace = true; });
			$wire->users->setCurrentUser($user);
			$denied = false;
			try { $wire->wire(new ProcessField())->init(); }
			catch(WirePermissionException $e) { $denied = true; }
			$this->check('old delegated permission cannot initialize field administration', true, $denied);
			foreach(array('form', 'preview', 'commit') as $stage) {
				$wire->input->post->removeAll();
				if($stage === 'preview') $wire->input->post->set('import_data', '{}');
				if($stage === 'commit') $wire->input->post->set('submit_commit', 1);
				$denied = false;
				try { $module->executeImport(); }
				catch(WirePermissionException $e) { $denied = true; }
				$this->check("delegated import $stage is denied even on an already initialized module", true, $denied);
			}
			$wire->users->setCurrentUser($superuser);
			$wire->input->post->removeAll();
			$form = $module->executeImport();
			$this->check('superuser can still open the normal field import form', true, strpos($form, 'import_data') !== false);
		} finally {
			$wire->users->setCurrentUser($superuser);
			if($module && $hook) $module->removeHook($hook);
			$wire->wire('processHeadline', $previousHeadline);
			$wire->input->post->removeAll()->setArray($previousPost);
			if($user && $user->id) $wire->users->delete($user);
			if($role && $role->id) $wire->roles->delete($role);
			if($createdPermission && $permission && $permission->id) $wire->permissions->delete($permission);
			$wire->users->setCurrentUser($previousUser);
		}
	}

	/**
	 * An unchecked config checkbox is stored as 0 so it does not revert to a checked default
	 *
	 * processwire/processwire-issues#1353
	 *
	 */
	protected function testImportNewFieldClass() {
		// a new field created by import uses the Field class of its Fieldtype
		require_once(__DIR__ . '/ProcessFieldExportImport.php');
		$importer = $this->wire(new ProcessFieldExportImport());
		$method = new \ReflectionMethod($importer, 'newField');
		$method->setAccessible(true);
		$tests = array('FieldtypePage' => 'PageField', 'FieldtypeText' => 'TextField', 'FieldtypeWireTestMissing' => 'Field', '' => 'Field');
		foreach($tests as $type => $class) {
			$field = $method->invoke($importer, 'wiretest_import_new', array('type' => $type));
			$this->check("import of new field with type '$type' uses $class", $class, $field->className());
			$this->check("import of new field with type '$type' leaves type for import to set", '', (string) $field->type);
		}
	}

	protected function testUncheckedConfigCheckbox() {
		$wire = $this->wire();
		$database = $wire->database;
		$fields = $wire->fields;
		$field = $wire->wire(new Field());
		$field->type = $wire->fieldtypes->get('FieldtypeText');
		$field->name = uniqid('wiretest_field_checkbox_');
		$field->set('enabledByDefault', 1);
		try {
			$fields->save($field);
			$wrapper = $wire->wire(new InputfieldWrapper());
			$checkbox = $wire->modules->get('InputfieldCheckbox'); /** @var InputfieldCheckbox $checkbox */
			$checkbox->attr('name', 'enabledByDefault');
			$wrapper->add($checkbox);
			$checkbox = $wire->modules->get('InputfieldCheckbox'); /** @var InputfieldCheckbox $checkbox */
			$checkbox->attr('name', 'customUnchecked');
			$checkbox->uncheckedValue = 'inactive';
			$wrapper->add($checkbox);
			$post = [];
			$wrapper->processInput($wire->wire(new WireInputData($post)));
			$process = $wire->wire(new WireTestable_ProcessField());
			$process->saveInputfieldsForTest($field, $wrapper);
			$this->check('unchecked config checkbox is set as 0', 0, $field->get('enabledByDefault'));
			$this->check('custom unchecked value is kept', 'inactive', $field->get('customUnchecked'));
			$fields->save($field);
			$query = $database->prepare('SELECT data FROM fields WHERE id=:id');
			$query->bindValue(':id', $field->id, \PDO::PARAM_INT);
			$query->execute();
			$data = json_decode((string) $query->fetchColumn(), true);
			$query->closeCursor();
			$this->check('unchecked config checkbox is stored', true, is_array($data) && array_key_exists('enabledByDefault', $data));
			$this->check('and is stored as 0', 0, is_array($data) && isset($data['enabledByDefault']) ? $data['enabledByDefault'] : null);
		} finally {
			if($field->id) $fields->delete($field);
		}
	}
}

/**
 * Exposes ProcessField::saveInputfields() for tests
 *
 */
class WireTestable_ProcessField extends ProcessField {
	public function saveInputfieldsForTest(Field $field, InputfieldWrapper $wrapper) {
		$this->field = $field;
		$this->saveInputfields($wrapper);
	}
}

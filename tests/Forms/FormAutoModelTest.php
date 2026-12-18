<?php
declare(strict_types=1);

namespace Forms;

use PHPUnit\Framework\TestCase;
use TypeRocket\Elements\BaseForm;
use TypeRocket\Models\WPOption;
use TypeRocket\Models\WPPost;
use TypeRocket\Models\WPUser;
use TypeRocket\Utility\ModelField;

/**
 * A form made without a model picks one from the WordPress globals. These
 * tests pin that order, and that naming the model keeps the globals out of it.
 */
class FormAutoModelTest extends TestCase
{
    protected const GLOBALS = ['post', 'comment', 'user_id', 'taxonomy', 'tag_ID', 'screen'];

    protected $saved = [];

    protected function setUp(): void
    {
        foreach (static::GLOBALS as $name) {
            $this->saved[$name] = $GLOBALS[$name] ?? null;
            unset($GLOBALS[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach (static::GLOBALS as $name) {
            if ($this->saved[$name] === null) {
                unset($GLOBALS[$name]);
            } else {
                $GLOBALS[$name] = $this->saved[$name];
            }
        }
    }

    public function testFormWithNoGlobalsUsesTheOptionModel()
    {
        $form = new BaseForm();

        $this->assertInstanceOf(WPOption::class, $form->getModel());
        $this->assertNull($form->getItemId());
    }

    public function testFormUsesTheUserModelWhenUserIdGlobalIsSet()
    {
        $GLOBALS['user_id'] = 1;

        $form = new BaseForm();

        $this->assertInstanceOf(WPUser::class, $form->getModel());
        $this->assertEquals(1, $form->getItemId());
    }

    public function testFormUsesThePostModelBeforeTheUserModel()
    {
        $GLOBALS['post'] = get_post(1);
        $GLOBALS['user_id'] = 1;

        $form = new BaseForm();

        $this->assertInstanceOf(WPPost::class, $form->getModel());
        $this->assertEquals(1, $form->getItemId());
    }

    public function testModelClassGivenToTheFormIgnoresUserIdGlobal()
    {
        $GLOBALS['user_id'] = 1;

        $form = new BaseForm(WPOption::class, 'update');

        $this->assertInstanceOf(WPOption::class, $form->getModel());
        $this->assertSame('update', $form->getAction());
    }

    public function testModelInstanceGivenToTheFormIgnoresUserIdGlobal()
    {
        $GLOBALS['user_id'] = 1;

        $form = new BaseForm(new WPOption);

        $this->assertInstanceOf(WPOption::class, $form->getModel());
    }

    public function testResourceNameGivenToTheFormIgnoresUserIdGlobal()
    {
        $GLOBALS['user_id'] = 1;

        $form = new BaseForm('option');

        $this->assertInstanceOf(WPOption::class, $form->getModel());
    }

    public function testSetModelOverridesTheModelPickedFromGlobals()
    {
        $GLOBALS['user_id'] = 1;

        $form = (new BaseForm())->setModel(WPOption::class);

        $this->assertInstanceOf(WPOption::class, $form->getModel());
    }

    public function testFormWithOptionModelReadsOptionsWhileUserIdGlobalIsSet()
    {
        $GLOBALS['user_id'] = 1;

        update_option('tr_form_auto_model_test', 'from options');

        try {
            $value = (new BaseForm(WPOption::class, 'update'))->text('tr_form_auto_model_test')->getValue();
        } finally {
            delete_option('tr_form_auto_model_test');
        }

        $this->assertSame('from options', $value);
    }

    public function testUserFieldHelperUsesUserIdGlobalUnlessGivenAUser()
    {
        $other = wp_insert_user([
            'user_login' => 'tr_auto_model_user',
            'user_pass' => wp_generate_password(),
            'user_email' => 'tr_auto_model_user@example.test',
        ]);

        $this->assertIsInt($other);

        try {
            $GLOBALS['user_id'] = $other;

            $fromGlobal = ModelField::user('user_login');
            $fromArgument = ModelField::user('user_login', 1);
        } finally {
            wp_delete_user($other);
        }

        $this->assertSame('tr_auto_model_user', $fromGlobal);
        $this->assertSame(get_userdata(1)->user_login, $fromArgument);
    }
}

<?php
namespace TypeRocket\Http\Rewrites;

use TypeRocket\Elements\BaseForm;
use TypeRocket\Utility\Helper;

class FormLocator
{
    /**
     * Build the form for a new Builder or Matrix component.
     *
     * Keep the submitted form prefix and parent group when assigning the
     * component's row key.
     *
     * @param string $group The Builder or Matrix field group.
     * @param string $type The registered component key.
     *
     * @return BaseForm
     */
    public function getForm($group, $type)
    {
        $formGroup = $_POST['form_group'] ?? null;
        $prefix = $_POST['_tr_form_prefix'] ?? null;
        $index = Helper::componentRowKey();

        $form_class = \TypeRocket\Core\Config::get('app.class.form', BaseForm::class);
        /** @var BaseForm $form */
        $form = new $form_class;

        $form->setPopulate(false)->setDebugStatus(false);

        if( $formGroup ) {
            $formGroup .= '.';
        }

        if($prefix) {
            $form->setPrefix($prefix);
        }

        $form->setGroup($formGroup . "{$group}.{$index}.{$type}");

        return $form;
    }
}
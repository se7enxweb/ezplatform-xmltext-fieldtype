<?php
/**
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\EzPlatformXmlTextFieldTypeBundle\Command;

use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ConvertXmlTextToRichTextCommandSubProcess extends ConvertXmlTextToRichTextCommand
{
    protected function configure()
    {
        parent::configure();
        $this
            ->setName('ezxmltext:convert-to-richtext-sub-process')
            ->setDescription('internal command used by ezxmltext:convert-to-richtext')
            ->addOption('after-id', null, InputOption::VALUE_REQUIRED, 'Id of the field before the first one')
            ->addOption('after-version', null, InputOption::VALUE_REQUIRED, 'Version of the field before the first one')
            ->addOption('last-id', null, InputOption::VALUE_REQUIRED, 'Id of the last field')
            ->addOption('last-version', null, InputOption::VALUE_REQUIRED, 'Version of the last field');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $this->baseExecute($input, $output, $dryRun);

        $rows = $this->getFieldRowsBetween(
            [(int) $input->getOption('after-id'), (int) $input->getOption('after-version')],
            [(int) $input->getOption('last-id'), (int) $input->getOption('last-version')]
        );
        $this->convertFields($dryRun, $rows, !$input->getOption('disable-duplicate-id-check'), !$input->getOption('disable-id-value-check'));

        // Fields that were left unchanged are in the log for the main process. It ends with the exit code for them.
    }
}

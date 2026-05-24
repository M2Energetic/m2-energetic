<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Console\Command;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Service\UrlFetcherService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CollectSamplesCommand extends Command
{
    private const COMMAND_NAME = 'energetic:collect-samples';
    private const ARGUMENT_FULL_ACTION_NAME = 'full_action_name';
    private const OPTION_STORE_ID = 'store_id';
    private const OPTION_PATH = 'path';
    private const OPTION_CUSTOMER_ID = 'customer-id';
    private const SUPPORTED_FULL_ACTION_NAMES = [
        'catalog_product_view',
    ];
    private const OUTPUT_DIRECTORY = BP.'/var/energetic/samples';

    /**
     * @var EnergeticConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var UrlFetcherService
     */
    private $urlFetcherService;

    public function __construct(
        EnergeticConfigProvider $energeticConfigProvider,
        UrlFetcherService $urlFetcherService,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->urlFetcherService = $urlFetcherService;
    }

    /**
     * @return void
     */
    protected function configure()
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Dispatch URL paths internally and collect samples of SQL queries');

        $this->addArgument(
            self::ARGUMENT_FULL_ACTION_NAME,
            InputArgument::OPTIONAL,
            'Full action name, e.g. catalog_product_view',
            'catalog_product_view'
        );

        $this->addOption(
            self::OPTION_STORE_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Store ID, e.g. 2',
            1
        );

        $this->addOption(
            self::OPTION_PATH,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Request path, e.g. /my-product.html - can be specified multiple times'
        );

        $this->addOption(
            self::OPTION_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID to emulate as logged in before dispatching the frontend request'
        );
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $isEnabled = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::IS_ENABLED,
            true
        );
        if (!$isEnabled) {
            return 0;
        }

        $fullActionName = $input->getArgument(self::ARGUMENT_FULL_ACTION_NAME);
        if (!in_array($fullActionName, self::SUPPORTED_FULL_ACTION_NAMES)) {
            $output->writeln('<error>Unsupported full action name: ' . $fullActionName . '</error>');
            return 0;
        }

        $storeId = (int) $input->getOption(self::OPTION_STORE_ID);
        $paths = $input->getOption(self::OPTION_PATH);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);

        foreach ($paths as $requestPath) {
            foreach (array_unique([null, $customerId]) as $requestCustomerId) {
                foreach ([true, false] as $isColdRequest) {
                    $output->writeln(
                        sprintf(
                            <<<EOT
<info>Requesting: %s
Customer ID: %s
Is cold request: %s</info>
EOT
                            ,
                            $requestPath,
                            $requestCustomerId ? $requestCustomerId : 'null',
                            $isColdRequest ? 'yes' : 'no'
                        )
                    );

                    [
                        'status' => $status,
                        'html_length' => $htmlLength,
                        'html' => $html,
                    ] = $this->urlFetcherService->execute(
                        $storeId,
                        $requestPath,
                        $requestCustomerId,
                        $isColdRequest
                    );

                    if ($output->isVeryVerbose()) {
                        $output->writeln('');
                        $output->writeln('<comment>Response body:</comment>');
                        $output->writeln($html);
                    }
                    $output->writeln('<info>Response status:</info> ' . $status);
                    $output->writeln('<info>Response length:</info> ' . $htmlLength);
                    $output->writeln('');
                }
            }
        }

        return 0;
    }
}

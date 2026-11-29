<?php

namespace Mrezdev\LaravelTalkto\Console\Commands;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Mrezdev\LaravelTalkto\Contracts\TalktoRecoveryContract;
use Mrezdev\LaravelTalkto\Data\TalktoRecoveryResultData;
use Mrezdev\LaravelTalkto\Support\TalktoRecoveryRequest;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class RecoverTalktoMessageCommand extends Command
{
    private const INVESTIGATION_REQUIRED = 3;

    protected $signature = 'talkto:recover-message
        {message_id : Original public message ID}
        {--direction= : incoming or outgoing}
        {--operator= : Opaque operator reference}
        {--reason= : Recovery reason or approved reason code}
        {--request-id= : Existing recovery authorization UUID}
        {--dry-run : Inspect without executing recovery}
        {--execute : Execute the authorized recovery}
        {--json : Output structured JSON}';

    protected $description = 'Inspect or execute controlled recovery for one original Talkto message.';

    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ExceptionInterface) {
            // Syntax errors such as missing arguments occur before handle().
            return $this->invalidInput(
                $output,
                $input->hasParameterOption('--json', true),
                $input->hasParameterOption('--execute', true) ? 'recover' : 'inspect',
                'invalid_command_syntax',
                'Invalid command syntax. See talkto:recover-message --help for required arguments and supported options.',
            );
        }
    }

    public function handle(): int
    {
        $execute = $this->option('execute');
        $dryRun = $this->option('dry-run');
        $json = $this->option('json');
        $operation = $execute === true ? 'recover' : 'inspect';

        if (! is_bool($execute) || ! is_bool($dryRun) || ! is_bool($json)) {
            return $this->invalidInput($this->output, $json === true, $operation, 'invalid_command_syntax', 'Use --dry-run, --execute, and --json as switches without values.');
        }

        if ($execute && $dryRun) {
            return $this->invalidInput($this->output, $json, $operation, 'conflicting_execution_options', 'Choose either --dry-run or --execute.');
        }

        $messageId = $this->argument('message_id');
        $direction = $this->option('direction');
        $operator = $this->option('operator');
        $reason = $this->option('reason');
        $requestId = $this->option('request-id');

        try {
            $request = new TalktoRecoveryRequest(
                messageId: is_string($messageId) ? $messageId : '',
                direction: is_string($direction) ? $direction : '',
                operatorId: is_string($operator) ? $operator : '',
                operatorType: 'cli',
                reason: is_string($reason) ? $reason : '',
                requestId: is_string($requestId) ? $requestId : '',
            );
        } catch (InvalidArgumentException) {
            return $this->invalidInput(
                $this->output,
                $json,
                $operation,
                'invalid_recovery_request',
                'Provide a valid public message ID, --direction, --operator, --reason, and existing --request-id UUID.',
            );
        }

        try {
            $recovery = $this->laravel->make(TalktoRecoveryContract::class);
            $result = $execute ? $recovery->recover($request) : $recovery->inspect($request);
        } catch (Throwable) {
            // A custom implementation may throw after dispatch. Do not report definite failure.
            $result = TalktoRecoveryResultData::fromEngineResult($operation, [
                'status' => $execute ? 'investigation_required' : 'denied',
                'reason' => $execute ? 'recovery_execution_unknown' : 'recovery_inspection_failed',
            ]);
        }

        if ($result->operation !== $operation) {
            $result = TalktoRecoveryResultData::fromEngineResult($operation, []);
        }

        try {
            if ($json) {
                $this->writeJson($this->output, $result->toArray());
            } else {
                $this->renderHuman($result);
            }
        } catch (Throwable) {
            // A broken output stream must not make an executed request look invalid.
            return $execute ? self::INVESTIGATION_REQUIRED : self::FAILURE;
        }

        return match ($result->status) {
            'eligible', 'completed' => self::SUCCESS,
            'denied', 'failed', 'dispatch_failed' => self::FAILURE,
            default => self::INVESTIGATION_REQUIRED,
        };
    }

    private function invalidInput(OutputInterface $output, bool $json, string $operation, string $reason, string $message): int
    {
        if ($json) {
            $this->writeJson($output, [
                'operation' => $operation,
                'status' => 'invalid_input',
                'reason' => $reason,
                'message' => $message,
            ]);
        } else {
            $output->writeln('Invalid input. '.$message, OutputInterface::OUTPUT_RAW);
        }

        return self::INVALID;
    }

    private function writeJson(OutputInterface $output, array $data): void
    {
        $output->writeln(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES),
            OutputInterface::OUTPUT_RAW,
        );
    }

    private function renderHuman(TalktoRecoveryResultData $result): void
    {
        if ($result->operation === 'inspect') {
            $this->line('Read-only inspection. No recovery was executed.');
        }

        if ($result->isEligible()) {
            $this->info('Eligible for controlled recovery.');
            $this->line('Direction: '.OutputFormatter::escape($result->snapshot['direction'] ?? 'unavailable'));
            $this->line('Failure category: '.OutputFormatter::escape($result->category ?? 'unavailable'));
            $this->line('Pre-execution message status: '.OutputFormatter::escape($result->snapshot['overall_status'] ?? 'unavailable'));
            $this->line(match ($result->action) {
                'process_original' => 'Recovery action: Process the original incoming message on the destination service.',
                'redeliver_original' => 'Recovery action: Redeliver the original outgoing message from the source service.',
                'redeliver_callback' => 'Recovery action: Redeliver the original callback from its sending service.',
                default => 'Review this recovery before proceeding.',
            });
            $this->line('Use --execute to request recovery. Eligibility and authorization will be checked again.');

            return;
        }

        if ($result->requiresInvestigation()) {
            $this->warn('Investigation required. Recovery may already have executed.');
            $this->line('The outcome is uncertain and the message may remain protected. Investigate before taking further action. Repeating recovery may be unsafe.');
        } else {
            $this->line(match ($result->status) {
                'denied' => $result->operation === 'inspect' ? 'Inspection denied.' : 'Recovery denied.',
                'failed' => 'The destination handler reported a final failure.',
                'dispatch_failed' => 'Recovery dispatch failed. The recovery job was not published.',
                'completed' => match ($result->reason) {
                    'transport_completed' => 'Transport completed. Destination business success is unconfirmed.',
                    'handler_completed' => 'The destination handler completed. Delivery of its result to the source is unconfirmed.',
                    'handler_skipped' => 'The destination handler returned a skipped result.',
                    'destination_result_confirmed' => 'A verified result confirmed destination success.',
                    default => 'Controlled recovery completed.',
                },
                default => 'The recovery outcome could not be established.',
            });
        }

        if ($result->requiresInvestigation() && $result->transportOutcome === 'transport_completed') {
            $this->line('Transport completed.');
        }

        if ($result->destinationOutcome === 'destination_failure_reported') {
            $this->line('The destination reported a failure. Its relationship to this delivery remains unconfirmed.');
        }

        if ($result->reason !== null) {
            $this->line('Reason: '.OutputFormatter::escape($result->reason));
            $explanation = $this->explainReason($result->reason);
            if ($explanation !== null) {
                $this->line($explanation);
            }
        }
    }

    private function explainReason(string $reason): ?string
    {
        return match ($reason) {
            'authorization_required' => 'No trusted recovery authority is configured.',
            'authorization_denied' => 'The trusted authority did not authorize this request for the current principal.',
            'wrong_service' => 'Run recovery on the service that owns the message in the selected direction.',
            'message_not_found' => 'No original message was available for this authorized inspection. Check its public ID and owning service.',
            'unsupported_direction' => 'The message does not match the requested direction.',
            'recovery_allowance_missing' => 'The host authority did not find a durable recovery allowance.',
            'recovery_allowance_consumed' => 'The one-time recovery allowance has already been consumed.',
            'destination_owns_failure' => 'Inspect the incoming message on the destination service. Resending the outgoing message will not rerun its handler.',
            'business_outcome_uncertain' => 'The previous business outcome or required recovery evidence could not be established.',
            'unsafe_worker_ownership' => 'Prior workers have not been verified as stopped or safely fenced.',
            'audit_reason_unavailable' => 'The host authority must supply a durable approval reference for the supplied reason.',
            'unsupported_runtime_configuration' => 'The current runtime does not satisfy the controlled recovery requirements.',
            'incompatible_storage' => 'The message and recovery allowance require compatible transactional storage.',
            'open_transaction' => 'Run recovery outside a surrounding database transaction.',
            'reliable_callback_investigation_required', 'active_dispatch_claim', 'active_processing' => 'The original message is protected or still active. Review its existing processing evidence.',
            'terminal_success' => 'The original message already has a terminal successful outcome.',
            'recovery_evidence_missing', 'invalid_stored_payload', 'conflicting_dead_letter', 'unsupported_status' => 'The original message does not meet the required state and evidence conditions.',
            'recovery_inspection_failed', 'recovery_claim_failed', 'unrecognized_recovery_result' => 'Check the host authority and recovery storage before further action.',
            default => null,
        };
    }
}

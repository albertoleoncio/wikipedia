<?php

class ProposalAnalyzer
{
    public static function analyze(array $proposal): array
    {
        $approvals = $proposal['concordo'];
        $rejections = $proposal['discordo'];
        $elapsed = $proposal['elapsed'];

        if ($proposal['bot'] !== 's') {
            return [
                'status' => 'SKIP',
                'reason' => "A proposta não está marcada como pendente (bot={$proposal['bot']}).",
                'required_approvals' => null,
            ];
        }

        if ($elapsed < 7200) {
            $minimumApprovals = 6;
        } elseif ($elapsed < 14400) {
            $minimumApprovals = 5;
        } elseif ($elapsed < 21600) {
            $minimumApprovals = 3;
        } elseif ($elapsed < 43200) {
            $minimumApprovals = 2;
        } elseif ($elapsed < 86400) {
            $minimumApprovals = 1;
        } else {
            $minimumApprovals = (int)ceil(($approvals + $rejections) * 0.75);
        }

        if ($elapsed < 86400 && $rejections > 0) {
            return [
                'status' => 'SKIP',
                'reason' => "Ainda não completou 24 horas e há {$rejections} voto(s) contrário(s); a proposta aguarda o prazo.",
                'required_approvals' => $minimumApprovals,
            ];
        }

        if ($elapsed < 86400 && $approvals < $minimumApprovals) {
            return [
                'status' => 'SKIP',
                'reason' => "Aguardando votos: precisa de {$minimumApprovals} apoio(s) nesta faixa de tempo.",
                'required_approvals' => $minimumApprovals,
            ];
        }

        if ($approvals >= $minimumApprovals) {
            $reason = $elapsed < 86400
                ? "Atingiu o mínimo de {$minimumApprovals} apoio(s) antes do prazo de 24 horas."
                : "Com mais de 24 horas, atingiu o mínimo de 75%: {$approvals}/" . ($approvals + $rejections) . ' apoio(s).';

            return [
                'status' => 'APPROVED',
                'reason' => $reason,
                'required_approvals' => $minimumApprovals,
            ];
        }

        return [
            'status' => 'REJECTED',
            'reason' => "Após 24 horas, não atingiu o mínimo de 75%: {$approvals}/" . ($approvals + $rejections) . ' apoio(s).',
            'required_approvals' => $minimumApprovals,
        ];
    }
}

<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\Group;
use App\Model\Entity\GroupTeam;
use App\Model\Entity\Match4;
use App\Model\Entity\Match4schedulingPattern;
use App\Model\Entity\TeamYear;
use Cake\I18n\DateTime;

/**
 * Matches Controller
 *
 * @property \App\Model\Table\MatchesTable $Matches
 * @property \App\Controller\Component\CalcComponent $Calc
 * @property \App\Controller\Component\GroupGetComponent $GroupGet
 * @property \App\Controller\Component\MatchGetComponent $MatchGet
 * @property \App\Controller\Component\PlayOffComponent $PlayOff
 * @property \App\Controller\Component\MatchTimelineImageComponent $MatchTimelineImage
 * @property \App\Controller\Component\SecurityComponent $Security
 */
class MatchesController extends AppController
{
    public function byId(string $id = '', string $adminView = ''): void
    {
        $conditionsArray = array('Matches.id' => (int)$id);
        $match = $this->MatchGet->getMatches($conditionsArray, 1, 1, (int)$adminView);

        $this->apiReturn($match);
    }

    public function byTeam(string $team_id = '', string $year_id = '', string $day_id = '', string $adminView = ''): void
    {
        $settings = $this->Cache->getSettings();
        $year_id = (int)$year_id ?: $settings['currentYear_id'];
        $day_id = (int)$day_id ?: $settings['currentDay_id'];

        $return = $this->MatchGet->getMatchesByTeam((int)$team_id, $year_id, $day_id, (int)$adminView);

        $return['currentRoundId'] = $this->RoundGet->getCurrentRoundId($year_id, $day_id);

        $this->apiReturn($return, $year_id, $day_id);
    }

    public function byReferee(): void
    {
        $return['matches'] = array();
        $postData = $this->request->getData();

        if (isset($postData['refereeName'])) {
            $settings = $this->Cache->getSettings();

            $conditionsArray = array(
                'refereeName LIKE' => '%' . $postData['refereeName'] . '%',
                'Groups.year_id' => $settings['currentYear_id'],
                'Groups.day_id' => $settings['currentDay_id'],
            );

            $return['matches'] = $this->MatchGet->getMatches($conditionsArray, 0, 0, 1);
        }

        $this->apiReturn($return);
    }

    public function byGroup(string $group_id = '', string $adminView = ''): void
    {
        $group = $this->GroupGet->getPrevAndNextGroup((int)$group_id);

        if ($group) {
            $showTime = $this->MatchGet->getScheduleShowTime($group['year_id'], $group['day_id'], (int)$adminView);
            if ($showTime !== 0) {
                $group['showTime'] = $showTime;
            } else {
                $group['rounds'] = $this->MatchGet->getMatchesByGroup($group);
                $group['currentRoundId'] = $this->RoundGet->getCurrentRoundId($group['year_id'], $group['day_id']);
            }
            $this->apiReturn($group, $group['year_id'], $group['day_id']);
        }

        $this->apiReturn(array());
    }

    public function pdfMatchesByGroup(): void
    {
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $settings = $this->Cache->getSettings();

            $groups = $this->fetchTable('Groups')->find('all', array(
                'fields' => array('id', 'name', 'year_id', 'day_id'),
                'conditions' => array('year_id' => $settings['currentYear_id'], 'day_id' => $settings['currentDay_id'], 'name !=' => 'Endrunde'),
                'order' => array('name' => 'ASC')
            ));

            $sports = $this->fetchTable('Sports')->find('all', array('conditions' => array('name !=' => 'Multi'), 'order' => array('id' => 'ASC')))->all();
            $year = $this->Cache->getCurrentYear()->toArray();
            $date = DateTime::createFromFormat('Y-m-d H:i:s', $year['day' . $settings['currentDay_id']]->i18nFormat('yyyy-MM-dd HH:mm:ss'));

            foreach ($groups as $group) {
                /**
                 * @var Group $group
                 */
                $group->rounds = $this->MatchGet->getMatchesByGroup($group->toArray());
                $group->date = $date;
            }

            $this->viewBuilder()->setTemplatePath('pdf');
            $this->viewBuilder()->enableAutoLayout(false);
            $this->viewBuilder()->setVar('groups', $groups);
            $this->viewBuilder()->setVar('settings', $settings);
            $this->viewBuilder()->setVar('sports', $sports);

            $this->pdfReturn();
        } else {
            $this->apiReturn(array());
        }
    }

    public function byRound(string $round_id = '', string $includeLogs = '', string $year_id = '', string $day_id = '', string $offset = ''): void
    {
        $round_id = (int)$round_id;
        $includeLogs = (int)$includeLogs;

        $settings = $this->Cache->getSettings();
        $year_id = (int)$year_id ?: $settings['currentYear_id'];
        $day_id = (int)$day_id ?: $settings['currentDay_id'];

        $adminView = $includeLogs; // sic! for admin and supervisor

        $showTime = $this->MatchGet->getScheduleShowTime($year_id, $day_id, $adminView);
        if ($showTime !== 0) {
            $return['showTime'] = $showTime;
        } else {
            $return['currentRoundId'] = $this->RoundGet->getCurrentRoundId($year_id, $day_id, (int)$offset);
            $round_id = $round_id > 0 ? $round_id : $return['currentRoundId'];
            $isPlayOffRound = $settings['usePlayOff'] > 0 && $round_id == $this->fetchTable('Rounds')->find('all')->count();

            $return['groups'] = $this->fetchTable('Groups')->find('all', array(
                'fields' => array('group_id' => 'id', 'group_name' => 'name', 'id', 'name'),
                'conditions' => array('year_id' => $year_id, 'day_id' => $day_id, 'name IN' => $isPlayOffRound ? array('Endrunde') : range('A', 'Z')),
                'order' => array('Groups.name' => 'ASC')
            ))->toArray();

            if ($round_id && count($return['groups']) > 0) {
                foreach ($return['groups'] as $group) {
                    /**
                     * @var Group $group
                     */
                    $conditionsArray = array(
                        'Groups.year_id' => $year_id,
                        'Groups.day_id' => $day_id,
                        'round_id' => $round_id,
                        'group_id' => $group->id,
                    );

                    // use parameter for same sort as Excel: $sortBySportId=!$includeLogs
                    $group->matches = $this->MatchGet->getMatches($conditionsArray, $includeLogs, 1, $adminView);

                    if ($isPlayOffRound && $includeLogs) {
                        $year = $this->Cache->getCurrentYear();
                        $group->playOffTeams = $this->PlayOff->getPlayOffWinLose($year);

                        $group->playOffTeams['all'] = $this->fetchTable('GroupTeams')->find('all', array(
                            'contain' => array(
                                'Groups' => array('fields' => array('year_id', 'day_id')),
                                'Teams' => array('fields' => array('id', 'name'))
                            ),
                            'conditions' => array('GroupTeams.canceled' => 0, 'Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => $settings['currentDay_id']),
                            'order' => array('Groups.id' => 'ASC', 'GroupTeams.calcRanking' => 'ASC')
                        ))->limit(8);
                    }
                }

                $return['round'] = $this->fetchTable('Rounds')->find()->where(['id' => $round_id])->first();
            }

            if ($adminView) {
                $conditionsArray = array( // get last remarks
                    'Groups.year_id' => $year_id,
                    'Groups.day_id' => $day_id,
                    'round_id >' => $round_id - 2,
                    'remarks IS NOT' => null,
                );

                $return['remarks'] = $this->MatchGet->getMatches($conditionsArray, 0, 4, 1); // sortBy 4: get last matches first
            }
        }

        $this->apiReturn($return);
    }

    public function saveMatchTeamIds(string $id = ''): void
    {
        $id = (int)$id;
        $match = false;
        $postData = $this->request->getData();

        if (isset($postData['team1_id']) && isset($postData['team2_id']) && isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $conditionsArray = array('Matches.id' => $id);
            $matches = $this->MatchGet->getMatches($conditionsArray, 1);
            if (is_array($matches)) {
                $match = $matches[0];
                /**
                 * @var Match4 $match
                 */
                $match->set('team1_id', $postData['team1_id']);
                $match->set('team2_id', $postData['team2_id']);
                $this->Matches->save($match);
            }
        }

        $this->apiReturn($match);
    }

    public function saveRefereeName(string $id = ''): void
    {
        $id = (int)$id;
        $match = false;
        $postData = $this->request->getData();

        if (isset($postData['refereeName']) && isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $conditionsArray = array('Matches.id' => $id);
            $matches = $this->MatchGet->getMatches($conditionsArray, 1);
            if (is_array($matches)) {
                $match = $matches[0];
                /**
                 * @var Match4 $match
                 */
                $match->set('refereeName', $postData['refereeName']);
                $this->Matches->save($match);
            }
        }

        $this->apiReturn($match);
    }

    public function saveRefereeTeamSubst(string $id = ''): void
    {
        $id = (int)$id;
        $match = false;
        $postData = $this->request->getData();

        if (isset($postData['refereeTeamSubst_id']) && isset($postData['password']) && $this->Security->checkUsernamePassword('supervisor', $postData['password'])) {
            $match = $this->fetchTable('Matches')->find('all', array(
                'conditions' => array('id' => $id)
            ))->first();

            /**
             * @var Match4 $match
             */
            $match->set('refereeTeamSubst_id', (int)$postData['refereeTeamSubst_id']);
            $this->Matches->save($match);
        }

        $this->apiReturn($match);
    }

    public function getRankingRefereeSubst(): void
    {
        $settings = $this->Cache->getSettings();

        $query = $this->Matches->find();

        $teams = $query
            ->select([
                'key' => 'Matches.refereeTeamSubst_id',
                'count' => $query->func()->count('*'),
            ])
            ->contain(['Teams4' => ['fields' => ['name']]])
            ->innerJoinWith('Groups')
            ->where([
                'Groups.year_id' => $settings['currentYear_id'],
                'Groups.day_id' => $settings['currentDay_id'],
                'Matches.refereeTeamSubst_id IS NOT' => null,
            ])
            ->groupBy(['Matches.refereeTeamSubst_id', 'Teams4.name'])
            ->orderBy(['count' => 'DESC', 'Teams4.name' => 'ASC'])
            ->all()
            ->toList();

        foreach ($teams as $index => $team) {
            $team->set('rank', $index + 1);
        }

        $this->apiReturn(['teams' => $teams]);
    }

    public function forceLogout(string $id = ''): void
    {
        $id = (int)$id;
        $match = false;
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('supervisor', $postData['password'])) {
            $conditionsArray = array('Matches.id' => $id);
            $matches = $this->MatchGet->getMatches($conditionsArray, 1);
            if (is_array($matches)) {
                $match = $matches[0];
                /**
                 * @var Match4 $match
                 */
                $newLog = $this->fetchTable('MatcheventLogs')->newEmptyEntity();
                $newLog->set('match_id', $match->id);
                $newLog->set('datetime', DateTime::now()->i18nFormat('yyyy-MM-dd HH:mm:ss'));
                $newLog->set('matchEvent_id', $this->fetchTable('Matchevents')->find()->where(['code' => 'LOGOUT'])->first()->get('id'));
                $this->fetchTable('MatcheventLogs')->save($newLog);
            }
        }

        $this->apiReturn($match);
    }

    public function confirmMulti(): void
    {
        $return = array();
        $postData = $this->request->getData();

        if (isset($postData['matches']) && isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $matches = json_decode($postData['matches'], true);
            $count = count($matches);

            if ($count > 0) {
                $c = 0;
                $settings = $this->Cache->getSettings();

                foreach ($matches as $m) {
                    $c++;
                    $id = (int)$m['id'];
                    $mode = (int)$m['mode'];
                    $a = $id ? $this->MatchGet->getMatches(array('Matches.id' => $id), 1) : false;
                    $a = is_array($a) ? $a : false;
                    $match = $a ? $a[0] : false;

                    if ($match && $match->isTime2confirm && $this->isConfirmable($match, $match->logsCalc, $mode)) {
                        /**
                         * @var Match4 $match
                         */
                        if ($mode == 1 && isset($postData['goals1']) && isset($postData['goals2']) && isset($postData['resultAdmin'])) {
                            $score1 = (int)$postData['goals1'];
                            $score2 = (int)$postData['goals2'];
                            $resultAdmin = (int)$postData['resultAdmin'];
                        } else {
                            $score1 = $match->logsCalc['score'][$match->team1_id] ?? 0;
                            $score2 = $match->logsCalc['score'][$match->team2_id] ?? 0;
                            $resultAdmin = 0;
                        }
                        // Goal factor
                        $factor = $this->fetchTable('Sports')->find()->where(['id' => $match->sport_id])->first()->get('goalFactor');

                        $rTrend = $match->logsCalc['teamWon'] ?? 0; // Mode 0: regular with same result (score and teamWon)

                        if ($mode == 1) { // like Score with not same result (score and teamWon)
                            $rTrend = $score1 - $score2 > 0 ? 1 : ($score1 - $score2 < 0 ? 2 : 0);
                        } else if ($mode == 2) { // like teamWon with not same result (score and teamWon)
                            $s1 = $rTrend == 1 ? max(array($score1, $score2)) : ($rTrend == 2 ? min(array($score1, $score2)) : $score1);
                            $s2 = $rTrend == 1 ? min(array($score1, $score2)) : ($rTrend == 2 ? max(array($score1, $score2)) : $score1);
                            $score1 = $s1;
                            $score2 = $s2;
                        } else if ($mode == 3) { // X:0-Wertung
                            $score1 = $this->Calc->getFactorsLeastCommonMultiple() / $factor;
                            $score2 = 0;
                            $rTrend = 3;
                        } else if ($mode == 4) { // 0:X-Wertung
                            $score1 = 0;
                            $score2 = $this->Calc->getFactorsLeastCommonMultiple() / $factor;
                            $rTrend = 4;
                        } else if ($mode == 5) { // X:X-Wertung
                            $score1 = 0;
                            $score2 = 0;
                            $rTrend = 5;
                        } else if ($mode == 6) { // 0:0-Wertung
                            $score1 = 0;
                            $score2 = 0;
                            $rTrend = 6;
                        }

                        $match->set('resultTrend', $rTrend);
                        $match->set('resultGoals1', (int)($score1 * $factor));
                        $match->set('resultGoals2', (int)($score2 * $factor));
                        $match->set('resultAdmin', (int)$resultAdmin);
                        $this->Matches->save($match);

                        // create event_log 'RESULT_CONFIRM'
                        $newLog = $this->fetchTable('MatcheventLogs')->newEmptyEntity();
                        $newLog->set('match_id', $match->id);
                        $newLog->set('datetime', DateTime::now()->i18nFormat('yyyy-MM-dd HH:mm:ss'));
                        $newLog->set('matchEvent_id', $this->fetchTable('Matchevents')->find()->where(['code' => 'RESULT_CONFIRM'])->first()->get('id'));
                        $this->fetchTable('MatcheventLogs')->save($newLog);

                        if ($settings['useLiveScouting']) {
                            //$this->loadComponent('MatchTimelineImage');
                            //$this->MatchTimelineImage->createMatchTimelineImage($match, $settings['currentYear_id']);
                        }

                        $return[$c] = $match->toArray();

                        if ($match->round->autoUpdateResults) {
                            if ($settings['doCalcRankingAfterRoundCompleteConfirmed'] && !$match->isPlayOff) {
                                if ($this->MatchGet->getMatchCountUnconfirmedByRound($match->round_id, $settings) == 0) {
                                    $return[$c]['calcRanking'] = $this->Calc->getCalcRanking();
                                }
                            } else {
                                $return[$c]['calcRanking'] = $this->Calc->getCalcRanking($match->team1_id, $match->team2_id, $c == $count);

                                if (in_array($match->isPlayOff % 10, array(2, 3))) { // Finale, 3rd place match
                                    $matches2PlayOff = $this->fetchTable('Matches')->find('all', conditions: ['isPlayOff >' => (int)($settings['currentYear_id'] . '0'), 'resultTrend IS' => null])->all();

                                    if ($matches2PlayOff->count() == 0) {
                                        $return[$c]['setEndRankingAndCalcTotal'] = $this->Calc->setCalcEndRanking();
                                        $return[$c]['showEndRanking'] = $this->Security->setSetting('showEndRanking', 1);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->apiReturn($return);
    }


    private function isConfirmable(\Cake\ORM\Entity $match, array $logsCalc, int $mode): bool
    {
        $settings = $this->Cache->getSettings();
        $group = $this->GroupGet->getGroupByMatchId($match->id);

        // only current Day
        if ($settings['currentYear_id'] == $group->year_id && $settings['currentDay_id'] == $group->day_id) {
            if ($mode == 0 && isset($logsCalc['teamWon'])) {
                /**
                 * @var Match4 $match
                 */
                // check plausibility
                if ($logsCalc['teamWon'] == 0 && ($logsCalc['score'][$match->team1_id] ?? 0) == ($logsCalc['score'][$match->team2_id] ?? 0)) {
                    return true;
                }
                if ($logsCalc['teamWon'] == 1 && ($logsCalc['score'][$match->team1_id] ?? 0) > ($logsCalc['score'][$match->team2_id] ?? 0)) {
                    return true;
                }
                if ($logsCalc['teamWon'] == 2 && ($logsCalc['score'][$match->team1_id] ?? 0) < ($logsCalc['score'][$match->team2_id] ?? 0)) {
                    return true;
                }
                return false;
            }

            // mode is not 0
            return true;
        }

        return false;
    }

    /**
     * @throws \Exception
     */
    public function addAllFromSchedulingPattern(): void
    {
        $matches = array();
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $settings = $this->Cache->getSettings();
            $year = $this->Cache->getCurrentYear();

            $conditionsArray = array('Groups.year_id' => $year->id, 'Groups.day_id' => $settings['currentDay_id']);
            $existingMatches = $this->MatchGet->getMatches($conditionsArray);

            if (!$existingMatches) {
                $teamYears = $this->fetchTable('TeamYears')->find('all', array(
                    'conditions' => array('year_id' => $year->id)
                ))->toArray();
                $teamYearsCanceled = $this->fetchTable('TeamYears')->find('all', array(
                    'conditions' => array('year_id' => $year->id, 'canceled' => 1)
                ))->toArray();

                if (count($teamYears) == $year->teamsCount) {
                    $settings = $this->Cache->getSettings();

                    $canceledTeamsArray = array();
                    if ($teamYearsCanceled) {
                        foreach ($teamYearsCanceled as $ty) {
                            /**
                             * @var TeamYear $ty
                             */
                            $canceledTeamsArray[] = $ty->team_id;
                        }
                    }

                    $groups = $this->fetchTable('Groups')->find('all', array(
                        'conditions' => array('year_id' => $year->id, 'day_id' => $settings['currentDay_id']),
                        'order' => array('id' => 'ASC')
                    ));

                    $teamsPerGroup = $this->getTeamsCountPerGroup($year);
                    $tableName = 'MatchschedulingPattern' . $teamsPerGroup;
                    $matchschedulings = $this->fetchTable($tableName)->find('all', array(
                        'order' => array('id' => 'ASC')
                    ));

                    foreach ($groups as $group) {
                        /**
                         * @var Group $group
                         */
                        if ($group->name != 'Endrunde') {
                            foreach ($matchschedulings as $matchscheduling) {
                                /**
                                 * @var Group $group
                                 * @var Match4schedulingPattern $matchscheduling
                                 */
                                $groupteam1 = $this->fetchTable('GroupTeams')->find('all', array(
                                    'conditions' => array('group_id' => $group->id, 'placeNumber' => $matchscheduling->placenumberTeam1)
                                ))->first();

                                $groupteam2 = $this->fetchTable('GroupTeams')->find('all', array(
                                    'conditions' => array('group_id' => $group->id, 'placeNumber' => $matchscheduling->placenumberTeam2)
                                ))->first();

                                $refGroup = $this->GroupGet->getRefereeGroup($group);
                                $groupteam3 = $refGroup && $matchscheduling->placenumberRefereeTeam ? $this->fetchTable('GroupTeams')->find('all', array(
                                    'conditions' => array('group_id' => $refGroup->id, 'placeNumber' => $matchscheduling->placenumberRefereeTeam)
                                ))->first() : null;

                                /**
                                 * @var GroupTeam $groupteam1
                                 * @var GroupTeam $groupteam2
                                 * @var GroupTeam|null $groupteam3
                                 */
                                $match = $this->Matches->newEmptyEntity();
                                $match->set('group_id', $group->id);
                                $match->set('round_id', $matchscheduling->round_id);
                                $match->set('sport_id', $matchscheduling->sport_id);
                                $match->set('team1_id', $groupteam1->team_id);
                                $match->set('team2_id', $groupteam2->team_id);
                                $match->set('refereeTeam_id', $groupteam3?->team_id);

                                if ($settings['useLiveScouting']) {
                                    $match->set('refereePIN', $this->createUniquePIN($matchscheduling->sport_id, $group->id, $matchscheduling->round_id));
                                }

                                $canceled = 0;
                                $canceled = in_array($groupteam1->team_id, $canceledTeamsArray) ? $canceled + 1 : $canceled;
                                $canceled = in_array($groupteam2->team_id, $canceledTeamsArray) ? $canceled + 2 : $canceled;
                                $match->set('canceled', $canceled);

                                if ($this->Matches->save($match)) {
                                    $matches[] = $match;
                                }
                            }
                        } else {
                            if ($settings['usePlayOff'] > 0) {
                                for ($i = 0; $i < $settings['usePlayOff']; $i++) {
                                    $match = $this->Matches->newEmptyEntity();
                                    $match->set('group_id', $group->id);
                                    $match->set('round_id', $this->fetchTable('Rounds')->find('all')->count()); // last Round
                                    $match->set('sport_id', 5); // sport=multi
                                    $match->set('isPlayOff', $this->PlayOff->getPlayOffNumber($i, $settings['usePlayOff'], $year->id));

                                    if ($this->Matches->save($match)) {
                                        $matches[] = $match;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $checkings = array(
            'matchesCount' => count($matches) ?: 0
        );

        $this->apiReturn($checkings);
    }

    /**
     * @throws \Exception
     */
    private function createUniquePIN(int $sportId, int $groupId, int $roundId): int
    {
        $settings = $this->Cache->getSettings();
        $str1 = (9 - $sportId) - 4 * random_int(0, 1);
        $str2 = 9 - $this->GroupGet->getGroupPosNumber($groupId);
        $str34 = str_pad((string)($roundId + 16 * random_int(0, 5)), 2, "0", STR_PAD_LEFT);
        $str5 = ($settings['currentDay_id'] - 1) + 2 * random_int(0, 4);

        return (int)($str1 . $str2 . $str34 . $str5);
    }

    public function getPIN(int $id): void
    {
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('supervisor', $postData['password'])) {
            $match = $this->Matches->find()->where(['id' => $id])->first();
            $this->apiReturn($match);
        }
    }

    // Supervisor overview
    public function refereeCanceledMatches(): void
    {
        $return['matches'] = array();
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('supervisor', $postData['password'])) {
            $settings = $this->Cache->getSettings();

            $conditionsArray = array(
                'resultTrend IS' => null,
                'canceled' => 0,
                'Groups.year_id' => $settings['currentYear_id'],
                'Groups.day_id' => $settings['currentDay_id'],
            );

            $matches = $this->MatchGet->getMatches($conditionsArray, 0, 0, 1);

            if (is_array($matches)) {
                foreach ($matches as $m) {
                    if ($m->isRefereeCanceled) {
                        $return['matches'][] = $m;
                    }
                }
            }
        }

        $this->apiReturn($return);
    }

    // Admin: change ref from canceled team (match_id1) with ref from non-canceled team (match_id2)
    public function changeReferees(int $id1, int $id2): void
    {
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $conditionsArray = array('Matches.id' => $id1);
            $m = $this->MatchGet->getMatches($conditionsArray, 0, 0, 1); // needed to access adminView field 'isRefereeCanceled'
            if (is_array($m)) {
                $match1 = $m[0];
                $match2 = $this->Matches->find()->where(['id' => $id2])->first();

                /**
                 * @var Match4 $match1
                 * @var Match4 $match2
                 */
                if ($match1->isRefereeCanceled) {
                    $ref2 = $match2->refereeTeam_id;
                    $match1->set('refereeTeam_id', $ref2);
                    $match2->set('refereeTeam_id', null); // referee is from canceled team -> better not to set (unique key)
                    $this->Matches->save($match1);
                    $this->Matches->save($match2);
                }
                $this->apiReturn($match1);
            }
        }
    }

    // Admin: change canceled team (match_id1) with non-canceled team (match_id2)
    public function changeTeams(int $id1, int $id2): void
    {
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $match1 = $this->Matches->find()->where(['id' => $id1])->first();
            $match2 = $this->Matches->find()->where(['id' => $id2])->first();

            /**
             * @var Match4|null $match1
             * @var Match4|null $match2
             */
            if ($match1 && $match2 && in_array($match1->canceled, array(1, 2)) && in_array($match2->canceled, array(1, 2))) {
                $t1 = $match1->canceled == 1 ? $match1->team1_id : $match1->team2_id; // canceled team
                $t2 = $match2->canceled == 1 ? $match2->team2_id : $match2->team1_id; // non-canceled team
                $match1->set(($match1->canceled == 1 ? 'team1_id' : 'team2_id'), $t2); // set to non-canceled team
                $match2->set(($match2->canceled == 1 ? 'team2_id' : 'team1_id'), $t1); // set to canceled team
                $match1->set('canceled', 0);
                $match2->set('canceled', 3);
                $match2->set('refereeTeam_id', null); // referee not needed anymore: open round for this ref for another match
                $this->Matches->save($match1);
                $this->Matches->save($match2);
            }
            $this->apiReturn($match1);
        }
    }

    // Admin: change referees to improve preferees
    // step1: within same round and same group, max 3 refereeJobs per sport
    // step2: overall rounds, but same group, max 3 refereeJobs per sport
    // step3: within same round and group, no-max refereeJobs per sport
    public function changeRefereesByPrefs(int $step = 1): void
    {
        $settings = $this->Cache->getSettings();
        $postData = $this->request->getData();
        $countRefsChanged = 0;

        if ($settings['useRefereePref'] && isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $conditionsArray = array(
                'Groups.year_id' => $settings['currentYear_id'],
                'Groups.day_id' => $settings['currentDay_id'],
                'Matches.refereeTeam_id IS NOT' => null,
            );
            $matches = $this->MatchGet->getMatches($conditionsArray);

            if (is_array($matches)) {
                foreach ($matches as $m1) {
                    /**
                     * @var Match4 $m1
                     */

                    // set because refereeTeam_id may have changed in loop before
                    $m1->set('refereeTeam_id', $this->Matches->find()->where(['id' => $m1->id])->first()->get('refereeTeam_id'));

                    if (!$this->MatchGet->isRefereePref($m1)) {
                        $conditionsArray = array_merge(
                            $conditionsArray,
                            array(
                                'Matches.group_id' => $m1->group_id,
                                'Matches.sport_id !=' => $m1->sport_id,
                                'Matches.refereeTeam_id !=' => $m1->refereeTeam_id
                            ));
                        $conditionsArray = array_merge(
                            $conditionsArray,
                            $step % 2 == 1 ?
                                array('Matches.round_id' => $m1->round_id)
                                : array('Matches.round_id !=' => $m1->round_id)
                        );
                        $matches2 = $this->MatchGet->getMatches($conditionsArray);

                        if (is_array($matches2)) {
                            foreach ($matches2 as $m2) {
                                /**
                                 * @var Match4 $m2
                                 */
                                $newRef1 = $m2->refereeTeam_id;
                                $newRef2 = $m1->refereeTeam_id;

                                if ($this->MatchGet->isRefereePref($m1, $newRef1) && $this->MatchGet->isRefereePref($m2, $newRef2)) {

                                    $maxRefereePerSport = 1 + floor(($step - 1) / 2); // max before change
                                    if ($this->MatchGet->countTeamRefereeBySport($newRef1, $m1->sport_id) <= $maxRefereePerSport
                                        && $this->MatchGet->countTeamRefereeBySport($newRef2, $m2->sport_id) <= $maxRefereePerSport) {

                                        if ($step % 2 == 1 || ($this->MatchGet->countTeamJobsByRound($newRef1, $m1->round_id) == 0
                                                && $this->MatchGet->countTeamJobsByRound($newRef2, $m2->round_id) == 0)) {
                                            $m1->set('refereeTeam_id', null); // temp because of unique value
                                            $m2->set('refereeTeam_id', null); // temp because of unique value

                                            if ($this->Matches->save($m1) && $this->Matches->save($m2)) {
                                                $m1->set('refereeTeam_id', $newRef1);
                                                $m2->set('refereeTeam_id', $newRef2);
                                                $this->Matches->save($m1);
                                                $this->Matches->save($m2);

                                                $countRefsChanged++;
                                                break;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->apiReturn(array('countRefsChangedByPrefs' . $step => $countRefsChanged));
    }

    /**
     * @throws \Exception
     */
    public function insertTestResults(): void
    {
        $matches = array();
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $settings = $this->Cache->getSettings();

            if ($settings['isTest'] ?? 0) {
                $conditionsArray = array(
                    'Groups.year_id' => $settings['currentYear_id'],
                    'Groups.day_id' => $settings['currentDay_id'],
                );

                $matches = $this->fetchTable('Matches')->find('all', array(
                    'contain' => array('Groups', 'Teams1', 'Teams2', 'Sports'),
                    'conditions' => $conditionsArray
                ))->toArray();

                foreach ($matches as $m) {
                    /**
                     * @var Match4 $m
                     */
                    if ($m->resultTrend === null && $m->team1_id > 0 && $m->team2_id > 0) {
                        $sportsFactor = $m->sport->goalFactor;
                        /*
                        $factor1 = ($m->teams1)->calcTotalPointsPerYear ? (int)(($m->teams1)->calcTotalPointsPerYear) / 7 : 1;
                        $factor2 = ($m->teams2)->calcTotalPointsPerYear ? (int)(($m->teams2)->calcTotalPointsPerYear) / 7 : 1;

                        $m->set('resultGoals1', (int)round(random_int(0, 44) / $sportsFactor * $factor1) * $sportsFactor);
                        $m->set('resultGoals2', (int)round(random_int(0, 44) / $sportsFactor * $factor2) * $sportsFactor);
                        */

                        $m->set('resultGoals1', (int)max((($m->teams1->calcPowerRankingPoints ?? 0) - ($m->teams2->calcPowerRankingPoints ?? 0)) / 2, random_int(0, 4)) * $sportsFactor);
                        $m->set('resultGoals2', (int)max((($m->teams2->calcPowerRankingPoints ?? 0) - ($m->teams1->calcPowerRankingPoints ?? 0)) / 2, random_int(0, 4)) * $sportsFactor);

                        $diff = (int)($m->resultGoals1 - $m->resultGoals2);
                        $m->set('resultTrend', $diff > 0 ? 1 : ($diff < 0 ? 2 : 0));
                        $this->Matches->save($m);
                    }

                }

                $this->Calc->getCalcRanking();
            }
        }

        $this->apiReturn(count($matches));
    }

}


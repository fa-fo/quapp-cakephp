<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\Group;
use App\Model\Entity\GroupTeam;
use App\Model\Entity\Match4schedulingPattern;
use App\Model\Entity\Round;
use App\Model\Entity\TeamYear;
use Cake\Cache\Cache;
use Cake\Datasource\ResultSetInterface;
use Cake\I18n\DateTime;

/**
 * GroupTeams Controller
 *
 * @property \App\Model\Table\GroupTeamsTable $GroupTeams
 * @property \App\Controller\Component\CalcComponent $Calc
 * @property \App\Controller\Component\GroupGetComponent $GroupGet
 * @property \App\Controller\Component\MatchGetComponent $MatchGet
 * @property \App\Controller\Component\SecurityComponent $Security
 */
class GroupTeamsController extends AppController
{
    // getRanking
    public function all(string $group_id = '', string $adminView = ''): void
    {
        $group_id = (int)$group_id;
        $adminView = (int)$adminView;
        $group = $this->GroupGet->getPrevAndNextGroup($group_id);

        if ($group) {
            $group['showRanking'] = 1;
            $settings = $this->Cache->getSettings();

            if (!$adminView && $group['year_id'] == $settings['currentYear_id']) {
                $group['isTest'] = $settings['isTest'];

                if ($group['day_id'] == 2 && $settings['showEndRanking'] == 0) {
                    $roundWithOffset = $this->fetchTable('Rounds')->find()->where(['id' => $this->RoundGet->getCurrentRoundId(0, 2, 10)])->first();
                    /**
                     * @var Round $roundWithOffset
                     */
                    $group['showRanking'] = $roundWithOffset->autoUpdateResults ?? !$settings['alwaysAutoUpdateResults'];
                }

                if ($group['day_id'] == $settings['currentDay_id']) {
                    $group['currentRoundId'] = $this->RoundGet->getCurrentRoundId(0, $settings['currentDay_id']);
                }
            }

            $group['groupTeams'] = $group['showRanking'] ? $this->getRanking($group) : null;

            $this->apiReturn($group, $group['year_id'], $group['day_id']);
        }

        $this->apiReturn(array());
    }

    private function getRanking(array $group): array
    {
        $groupTeams = $this->GroupTeams->find('all', array(
            'contain' => array(
                'Groups' => array('fields' => array('group_id' => 'Groups.id', 'group_name' => 'Groups.name', 'year_id', 'day_id', 'teamsCount')),
                'Teams' => array('fields' => array('name')),
            ),
            'conditions' => array('GroupTeams.group_id' => $group['id'], 'Groups.year_id' => $group['year_id'], 'Groups.day_id' => $group['day_id'], 'Teams.hidden' => 0),
            'order' => array('Groups.id' => 'ASC', 'GroupTeams.canceled' => 'ASC', 'GroupTeams.calcRanking' => 'ASC', 'Teams.name' => 'ASC')
        ))->toArray();

        if ($group['day_id'] == 1 && $group['year']['daysCount'] > 1) {
            $this->getRankingBorders($groupTeams, $group['teamsCount']);
        }

        return $groupTeams;
    }

    private function getRankingBorders(array $groupTeams, int $teamsPerGroup): void
    {
        $settings = $this->Cache->getSettings();

        foreach ($groupTeams as $gt) {
            /**
             * @var GroupTeam $gt
             */
            if ($gt->calcRanking > 0 && $gt->calcRanking < $gt->group->teamsCount) {
                if ($settings['usePlayOff'] > 0 && $gt->calcRanking == $settings['usePlayOff']) {
                    $gt->showBorderBottom = 1;
                }

                if ($settings['usePlayOff'] == 0) {
                    if ($gt->calcRankingSameRank == null) { // regular QuattFo
                        $gt->showBorderBottom = $gt->calcRanking % 4 ? 0 : 1;
                    } else { // for Memmelsdorf
                        // ranking => max. sameRank for Border-Bottom (0 = always)
                        // 80 teams, 5 groups -> $borderBottomRules = [4 => 2, 7 => 3, 10 => 4, 13 => 5, 16 => 6];
                        // 96 teams, 6 groups -> $borderBottomRules = [3 => 5, 6 => 3, 8 => 7, 11 => 5, 14 => 3, 16 => 7];
                        $borderBottomRules = array();

                        for ($i = 1; $i <= $settings['groupsCount']; $i++) {
                            $ceil = (int)ceil($teamsPerGroup * $i / $settings['groupsCount']);
                            $mod = $teamsPerGroup * $i % $settings['groupsCount'];
                            $borderBottomRules[$ceil] = $mod === 0 ? $settings['groupsCount'] + 1 : $mod + 1;
                        }

                        $rule = $borderBottomRules[$gt->calcRanking] ?? false;

                        if ($rule !== false) {
                            $gt->showBorderBottom = ($gt->calcRankingSameRank < $rule) ? 1 : 0;
                            $gt->showBorderTop = ($gt->calcRankingSameRank >= $rule) ? 1 : 0;
                        }
                    }
                }
            }
        }
    }

    public function pdfAllRankings(): void
    {
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $settings = $this->Cache->getSettings();

            $groups = $this->fetchTable('Groups')->find('all', array(
                'fields' => array('id', 'name', 'year_id', 'day_id', 'teamsCount'),
                'conditions' => array('year_id' => $settings['currentYear_id'], 'day_id' => $settings['currentDay_id'], 'name !=' => 'Endrunde'),
                'order' => array('name' => 'ASC')
            ));

            $year = $this->Cache->getCurrentYear()->toArray();
            $date = DateTime::createFromFormat('Y-m-d H:i:s', $year['day' . $settings['currentDay_id']]->i18nFormat('yyyy-MM-dd HH:mm:ss'));

            foreach ($groups as $group) {
                /**
                 * @var Group $group
                 */
                $group->year = $this->Cache->getCurrentYear();
                $group->groupTeams = $this->getRanking($group->toArray());
                $group->date = $date;
            }

            $this->viewBuilder()->setTemplatePath('pdf');
            $this->viewBuilder()->enableAutoLayout(false);
            $this->viewBuilder()->setVar('groups', $groups);
            $this->viewBuilder()->setVar('settings', $settings);

            $this->pdfReturn();
        } else {
            $this->apiReturn(array());
        }
    }

    // Admin: add teams to groups
    public function addAll(): void
    {
        $groupTeams = array();
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $settings = $this->Cache->getSettings();

            $oldGroupTeams = $this->GroupTeams->find('all', array(
                'contain' => array('Groups' => array('fields' => array('name', 'year_id', 'day_id'))),
                'conditions' => array('Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => $settings['currentDay_id']),
                'order' => array('GroupTeams.id' => 'ASC')
            ));

            if ($oldGroupTeams->count() == 0) {
                $groups = $this->fetchTable('Groups')->find('all', array(
                    'conditions' => array('year_id' => $settings['currentYear_id'], 'day_id' => $settings['currentDay_id']),
                    'order' => array('id' => 'ASC')
                ));

                if ($groups->count() > 0) {
                    $countGroup = 0;
                    foreach ($groups as $group) {
                        /**
                         * @var Group $group
                         */
                        if ($group->name != 'Endrunde') {
                            if ($settings['currentDay_id'] == 1) {
                                $groupTeams = array_merge($groupTeams, $this->addFromTeamYearsOrderById($group, $countGroup));
                            } else {
                                $groupTeams = array_merge($groupTeams, $this->addFromPrevDayRanking($group, $countGroup));
                            }
                        }
                        $countGroup++;
                    }
                }
            }
            Cache::delete('app_settings', ($_GET['place'] ?? 'default'));
        }

        $this->apiReturn(count($groupTeams));
    }

    private function addFromTeamYearsOrderById(Group $group, int $countGroup): array
    {
        $settings = $this->Cache->getSettings();
        $groupTeams = array();

        $teamYears = $this->fetchTable('TeamYears')->find('all', array(
            'conditions' => array('year_id' => $settings['currentYear_id']),
            'order' => array('id' => 'ASC')
        ))->offset($group->teamsCount * $countGroup)->limit($group->teamsCount);

        if ($teamYears->count() > 0) {
            $placeNumberCounter = 0;
            foreach ($teamYears as $ty) {
                /**
                 * @var TeamYear $ty
                 */
                $placeNumberCounter++;
                $groupteam = $this->GroupTeams->newEmptyEntity();
                $groupteam->set('group_id', $group->id);
                $groupteam->set('team_id', $ty->team_id);
                $groupteam->set('placeNumber', $placeNumberCounter);
                $groupteam->set('canceled', $ty->canceled);

                if ($this->GroupTeams->save($groupteam)) {
                    $groupTeams[] = $groupteam;
                }
            }
        }

        return $groupTeams;
    }


    private function addFromPrevDayRanking(Group $group, int $countGroup): array
    {
        $settings = $this->Cache->getSettings();
        $groupTeams = array();
        $orderArray = array('GroupTeams.calcRanking' => 'ASC', 'GroupTeams.calcPointsPlus' => 'DESC', 'GroupTeams.calcGoalsDiff' => 'DESC', 'GroupTeams.calcGoalsScored' => 'DESC', 'GroupTeams.group_id' => 'ASC');

        $prevGroupTeams = $this->GroupTeams->find('all', array(
            'contain' => array('Groups' => array('fields' => array('year_id', 'day_id'))),
            'conditions' => array('Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => ($settings['currentDay_id'] - 1)),
            'order' => $orderArray
        ))->offset($group->teamsCount * $countGroup)->limit($group->teamsCount);

        if ($prevGroupTeams->count() > 0) {
            $placeNumberCounter = 0;
            foreach ($prevGroupTeams as $pgt) {
                /**
                 * @var GroupTeam $pgt
                 */
                $placeNumberCounter++;
                $groupteam = $this->GroupTeams->newEmptyEntity();
                $groupteam->set('group_id', $group->id);
                $groupteam->set('team_id', $pgt->team_id);
                $groupteam->set('placeNumber', $placeNumberCounter);
                $groupteam->set('canceled', $pgt->canceled);

                if ($this->GroupTeams->save($groupteam)) {
                    $groupTeams[] = $groupteam;
                }
            }
        }

        return $groupTeams;
    }

    // Admin: change placeNumbers
    public function sortPlaceNumberAfterAddAll(string $sortMode = 'none', string $doPrecheck = '0'): void
    {
        $doCount = 0;
        $checks = array();
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $settings = $this->Cache->getSettings();

            $conditionsArray = array('Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => $settings['currentDay_id']);
            $existingMatches = $this->MatchGet->getMatches($conditionsArray);

            if (!$existingMatches) {
                $groups = $this->fetchTable('Groups')->find('all', array(
                    'conditions' => array('year_id' => $settings['currentYear_id'], 'day_id' => $settings['currentDay_id'], 'Groups.teamsCount >' => 4),
                    'order' => array('id' => 'ASC')
                ));

                if ($settings['groupsCount'] > 0) {
                    $g = ($groups->toArray())[0];
                    /**
                     * @var Group $g
                     */
                    $teamsCountPerGroup = $g->teamsCount;
                    $checks = (int)$doPrecheck > 0 ? $this->doPlaceNumberCheck(0) : array();

                    do {
                        $doCount++;
                        $rand4_array = array();

                        if ($sortMode == 'random4') {
                            $ra = range(0, 3);
                            for ($a = 0; $a < $settings['groupsCount']; $a++) { // each group separate random
                                for ($b = 0; $b < $teamsCountPerGroup / 4; $b++) { // each quartet separate random
                                    shuffle($ra);

                                    $c = 0;
                                    foreach ($ra as $v) { // need! because shuffle keeps combi key => value
                                        $ra[$c] = $v;
                                        $c++;
                                    }

                                    $rand4_array[$a][$b] = $ra; // for random placenumber sort
                                }
                            }
                        }

                        $rand2_array = array();

                        if ($sortMode == 'random2') {
                            $ra = range(0, $teamsCountPerGroup - 1);
                            for ($a = 0; $a < $settings['groupsCount']; $a++) { // each group separate random
                                shuffle($ra);

                                $c = 0;
                                foreach ($ra as $v) { // need! because shuffle keeps combi key => value
                                    $ra[$c] = $v;
                                    $c++;
                                }

                                $rand2_array[$a] = $ra; // for random placenumber sort
                            }
                        }

                        $options = array('sortmode' => $sortMode, 'checks' => $checks, 'settings' => $settings,
                            'rand4_array' => $rand4_array, 'rand2_array' => $rand2_array, 'teamsCountPerGroup' => $teamsCountPerGroup);

                        $groupTeams = $this->GroupTeams->find('all', array(
                            'contain' => array('Groups', 'Teams'),
                            'conditions' => array('Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => $settings['currentDay_id']),
                            'order' => array('GroupTeams.group_id' => 'ASC', 'GroupTeams.id' => 'ASC')
                        ))->formatResults(function (\Cake\Collection\CollectionInterface $results) use ($options) {
                            return $results->map(function ($row, $counter = 0) use ($options) {
                                // adding Calculated Fields
                                $prevRankingInQuartet = -1;
                                $prevGroupPosNumber = -1;

                                if ($options['settings']['currentDay_id'] > 1) {
                                    $prevGroupteam = $this->GroupTeams->find('all', array(
                                        'contain' => array('Groups' => array('fields' => array('year_id', 'day_id'))),
                                        'conditions' => array('GroupTeams.team_id' => $row['team_id'], 'Groups.year_id' => $options['settings']['currentYear_id'], 'Groups.day_id' => ($options['settings']['currentDay_id'] - 1)),
                                    ))->first();
                                    /**
                                     * @var GroupTeam $prevGroupteam
                                     */
                                    $row['prevPlaceNumber'] = $prevGroupteam->placeNumber;
                                    $row['prevGroupId'] = $prevGroupteam->group_id;

                                    $prevRankingInQuartet = ($prevGroupteam->calcRanking - 1) % 4;
                                    $prevGroupPosNumber = $this->GroupGet->getGroupPosNumber($prevGroupteam->group_id);
                                }

                                $groupPosNumber = $this->GroupGet->getGroupPosNumber($row['group_id']);
                                $row['groupPosNumber'] = $groupPosNumber;

                                switch ($options['sortmode']) {
                                    default:
                                    case 'none':  // no change
                                        $row['newPlaceNumber'] = $row['placeNumber'];
                                        break;
                                    case 'initial':
                                        $row['newPlaceNumber'] = ($counter % $options['teamsCountPerGroup']) + 1;
                                        break;
                                    case 'standard':  // group before ranking
                                        $row['newPlaceNumber'] = (int)($prevRankingInQuartet + 1 + $prevGroupPosNumber * 4);
                                        break;
                                    case 'ranking': // ranking before group
                                        $row['newPlaceNumber'] = (int)(($prevRankingInQuartet) * 4 + 1 + $prevGroupPosNumber);
                                        break;
                                    case 'random4':
                                        $row['newPlaceNumber'] = $this->getNewPlaceNumberRandom4($row['placeNumber'], $groupPosNumber, $options['rand4_array']);
                                        break;
                                    case 'random2':
                                        $row['newPlaceNumber'] = $this->getNewPlaceNumberRandom2($row['placeNumber'], $groupPosNumber, $options['rand2_array']);
                                        break;
                                }

                                if ($row['newPlaceNumber'] < 1 || $this->isCheckedAndOptimized($options['checks'], $options['sortmode'], $groupPosNumber)) {
                                    $row['newPlaceNumber'] = $row['placeNumber']; // no change: invalid or already optimized by random
                                }

                                $counter++; // sic! is used
                                return $row;
                            });
                        })->all();

                        // temp set because of unique values
                        foreach ($groupTeams as $gt) {
                            /**
                             * @var GroupTeam $gt
                             */
                            if ($gt->newPlaceNumber != $gt->placeNumber) {
                                $gt->set('placeNumber', (int)(1000 + $gt->newPlaceNumber));
                                $this->GroupTeams->save($gt);
                            }
                        }

                        foreach ($groupTeams as $gt) {
                            /**
                             * @var GroupTeam $gt
                             */
                            if ($gt->newPlaceNumber != $gt->placeNumber) {
                                $gt->set('placeNumber', $gt->newPlaceNumber);
                                $this->GroupTeams->save($gt);
                            }
                        }

                        // check has to be after all set
                        $checks = $this->getPlaceNumberChecks($groupTeams, $settings['groupsCount'], 0);

                    } while (!$this->isCheckedAndOptimized($checks, $sortMode) && $doCount < 100);
                }
            }
        }

        $checks['doCount'] = $doCount;
        $this->apiReturn($checks);
    }

    private function isCheckedAndOptimized(mixed $checks, string $sortMode = 'none', int $groupPosNumber = -1): bool
    {
        if ($groupPosNumber > -1) {
            return ($checks['countDoubleMatches']['countPrevLastYearMatchesSameSport'][$groupPosNumber] ?? 1) == 0
                && ($checks['countDoubleMatches']['countPrevLastDayMatches'][$groupPosNumber] ?? 1) == 0;
        }

        if (str_starts_with($sortMode, 'random')) {
            return (array_sum($checks['countDoubleMatches']['countPrevLastYearMatchesSameSport']) == 0
                && array_sum($checks['countDoubleMatches']['countPrevLastDayMatches']) == 0);
        }

        return true;
    }

    public function checkPlaceNumberAfterAddAll(): void
    {
        $checks = array();
        $postData = $this->request->getData();

        if (isset($postData['password']) && $this->Security->checkUsernamePassword('admin', $postData['password'])) {
            $checks = $this->doPlaceNumberCheck();
        }

        $this->apiReturn($checks);
    }


    private function doPlaceNumberCheck(int $mode = 1): array
    {
        $checks = array();
        $settings = $this->Cache->getSettings();

        $groups = $this->fetchTable('Groups')->find('all', array(
            'conditions' => array('year_id' => $settings['currentYear_id'], 'day_id' => $settings['currentDay_id'], 'Groups.teamsCount >' => 4),
            'order' => array('id' => 'ASC')
        ));

        $groupsCount = $groups->count();
        if ($groupsCount > 0) {
            $groupTeams = $this->GroupTeams->find('all', array(
                'contain' => array('Groups', 'Teams'),
                'conditions' => array('Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => $settings['currentDay_id']),
                'order' => array('GroupTeams.group_id' => 'ASC', 'GroupTeams.id' => 'ASC')
            ))->all();

            // check has to be after all set
            $checks = $this->getPlaceNumberChecks($groupTeams, $groupsCount, $mode);
        }

        return $checks;
    }

    // if mode == 0: only countPrevLastYearMatchesSameSport and countPrevLastDayMatches
    private function getPlaceNumberChecks(ResultSetInterface $groupTeams, int $groupsCount, int $mode = 1): array
    {
        $settings = $this->Cache->getSettings();
        $year = $this->Cache->getCurrentYear();

        $countPrevYearsMatches = 0;
        $countPrevYearsMatchesSameSport = 0;
        $countPrevLastYearMatchesSameSport = array_pad(array(), $groupsCount, 0);
        $countPrevLastDayMatches = array_pad(array(), $groupsCount, 0);

        $currentOpponentTeamRankingPointsPerYear = array();
        $currentOpponentTeamRankingPower = array();
        $currentOpponentTeamPrevRankings = array();

        $avgOpponentRankingPointsPerYear = array();
        $avgOpponentRankingPower = array();
        $avgOpponentPrevDayRanking = array();

        $teamsPerGroup = $this->getTeamsCountPerGroup($year);
        $tableName = 'MatchschedulingPattern' . $teamsPerGroup;
        $matchschedulings = $this->fetchTable($tableName)->find('all');

        $gtArray = array();
        foreach ($groupTeams as $gt) {
            $gtArray[$gt->group->name][$gt->placeNumber] = $gt;
        }

        for ($g = 0; $g < $groupsCount; $g++) {
            $groupName = $this->GroupGet->getGroupName($g);

            foreach ($matchschedulings as $msc) {
                /**
                 * @var Match4schedulingPattern $msc
                 */
                $conditionsArray = array(
                    'OR' => array(
                        'team1_id' => $gtArray[$groupName][$msc->placenumberTeam1]->team_id,
                        'team2_id' => $gtArray[$groupName][$msc->placenumberTeam1]->team_id
                    ),
                    'AND' => array(
                        'OR' => array(
                            'team1_id' => $gtArray[$groupName][$msc->placenumberTeam2]->team_id,
                            'team2_id' => $gtArray[$groupName][$msc->placenumberTeam2]->team_id
                        )));

                $countPrevLastYearMatchesSameSport[$g] += $this->fetchTable('Matches')
                    ->find('all', array('contain' => array('Groups'), 'conditions' => array_merge($conditionsArray, array('Groups.year_id' => $year->id - 1, 'sport_id' => $msc->sport_id))))
                    ->count();

                if ($settings['currentDay_id'] > 1) {
                    $countPrevLastDayMatches[$g] += $this->fetchTable('Matches')
                        ->find('all', array('contain' => array('Groups'), 'conditions' => array_merge($conditionsArray, array('Groups.year_id' => $year->id, 'Groups.day_id' => ($settings['currentDay_id'] - 1)))))
                        ->count();
                }

                if ($mode == 1) {
                    $countPrevYearsMatches += $this->fetchTable('Matches')
                        ->find('all', array('contain' => array('Groups'), 'conditions' => array_merge($conditionsArray, array('Groups.year_id !=' => $year->id))))
                        ->count();
                    $countPrevYearsMatchesSameSport += $this->fetchTable('Matches')
                        ->find('all', array('contain' => array('Groups'), 'conditions' => array_merge($conditionsArray, array('Groups.year_id !=' => $year->id, 'sport_id' => $msc->sport_id))))
                        ->count();

                    $currentOpponentTeamRankingPointsPerYear[$groupName][$msc->placenumberTeam1][] = ($gtArray[$groupName][$msc->placenumberTeam2]->team)->calcTotalPointsPerYear;
                    $currentOpponentTeamRankingPointsPerYear[$groupName][$msc->placenumberTeam2][] = ($gtArray[$groupName][$msc->placenumberTeam1]->team)->calcTotalPointsPerYear;

                    $currentOpponentTeamRankingPower[$groupName][$msc->placenumberTeam1][] = ($gtArray[$groupName][$msc->placenumberTeam2]->team)->calcPowerRankingPoints;
                    $currentOpponentTeamRankingPower[$groupName][$msc->placenumberTeam2][] = ($gtArray[$groupName][$msc->placenumberTeam1]->team)->calcPowerRankingPoints;

                    if ($settings['currentDay_id'] > 1) {
                        $currentOpponentTeamPrevRankings[$groupName][$msc->placenumberTeam2][] = $this->getOpponentTeamPrevRankings($gtArray[$groupName][$msc->placenumberTeam1], $settings);
                        $currentOpponentTeamPrevRankings[$groupName][$msc->placenumberTeam1][] = $this->getOpponentTeamPrevRankings($gtArray[$groupName][$msc->placenumberTeam2], $settings);
                    }
                }
            }

            if ($mode == 1) {
                $avgOpponentRankingPointsPerYear[$groupName] = $this->getStatistics($currentOpponentTeamRankingPointsPerYear[$groupName]);
                $avgOpponentRankingPower[$groupName] = $this->getStatistics($currentOpponentTeamRankingPower[$groupName]);

                if ($settings['currentDay_id'] > 1) {
                    $avgOpponentPrevDayRanking[$groupName] = $this->getStatistics($currentOpponentTeamPrevRankings[$groupName], 3);
                }
            }
        }

        $array0 = array(
            'countPrevLastYearMatchesSameSport' => $countPrevLastYearMatchesSameSport,
            'countPrevLastDayMatches' => $countPrevLastDayMatches,
        );
        $array1 = $mode == 1 ? array(
            'countPrevYearsMatches' => $countPrevYearsMatches,
            'countPrevYearsMatchesSameSport' => $countPrevYearsMatchesSameSport,
        ) : array();

        $countDoubleMatches = array_merge($array0, $array1);

        return array(
            'countDoubleMatches' => $countDoubleMatches,
            'avgOpponentRankingPointsPerYear' => $avgOpponentRankingPointsPerYear,
            'avgOpponentRankingPower' => $avgOpponentRankingPower,
            'avgOpponentPrevDayRanking' => $avgOpponentPrevDayRanking,
        );
    }

    private function getStatistics(array $currentOpponentArray, int $precision = 1): array
    {
        $return = array();
        $avgOpponent = array();

        foreach ($currentOpponentArray as $placenumber => $vArray) {
            $vArray = array_filter($vArray); // filter 0.0 and null
            if (count($vArray) > 0) {
                $avgOpponent[$placenumber] = array_sum($vArray) / count($vArray);
            }
        }

        if (count($avgOpponent) > 0) {
            $mean = array_sum($avgOpponent) / count($avgOpponent);

            $return = array(
                'max' => number_format(max($avgOpponent), $precision),
                'min' => number_format(min($avgOpponent), $precision),
                'avg' => number_format($mean, $precision),
                'stdDev' => number_format($this->Calc->stdDeviation($avgOpponent, $mean), $precision)
            );
        }

        return $return;
    }

    private function getOpponentTeamPrevRankings(GroupTeam $groupTeam, array $settings): int
    {
        $currentOpponentPrevGroupteam = $this->GroupTeams->find('all', array(
            'contain' => array('Groups' => array('fields' => array('year_id', 'day_id'))),
            'conditions' => array('GroupTeams.team_id' => $groupTeam->team_id, 'Groups.year_id' => $settings['currentYear_id'], 'Groups.day_id' => ($settings['currentDay_id'] - 1)),
        ))->first();
        /**
         * @var GroupTeam $currentOpponentPrevGroupteam
         */
        return $currentOpponentPrevGroupteam->calcRanking;
    }

    private function getNewPlaceNumberRandom4(int $placeNumber, int $groupPosNumber, array $rand4_array): int
    {
        // change only within a quartet
        $quNumber = (int)floor(($placeNumber % 100 - 1) / 4); // use $placeNumber % 100 because of temp value 1000 + x
        $quPosNumber = ($placeNumber % 100 - 1) % 4;

        return $quNumber * 4 + $rand4_array[$groupPosNumber][$quNumber][$quPosNumber] + 1;
    }

    private function getNewPlaceNumberRandom2(int $placeNumber, int $groupPosNumber, array $rand2_array): int
    {
        return $rand2_array[$groupPosNumber][$placeNumber % 100 - 1] + 1; // use $placeNumber % 100 because of temp value 1000 + x
    }
}

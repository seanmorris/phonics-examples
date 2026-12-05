<?php
declare(strict_types=1);
namespace TerrainSandbox;

use TerrainPhonics\Recipe;

/** A portable editor draft. Reading one validates the whole route before the editor adopts it. */
final class JourneyFile
{
	public static function direction(mixed $value): string
	{
		if(!in_array($value, ['eastbound', 'westbound'], true))
			throw new \InvalidArgumentException('Choose an eastbound or westbound journey.');
		return $value;
	}

	public static function read(string $json): array
	{
		$file=json_decode($json,true,64,JSON_THROW_ON_ERROR);
		if(!is_array($file) || ($file['format'] ?? null)!=='terrain-journey' || ($file['version'] ?? null)!==1)
			throw new \InvalidArgumentException('Choose a version 1 Terrain Journey file.');
		$layout=$file['layout'] ?? null;
		$span=$file['span'] ?? null;
		if(!in_array($layout,['direct','divide','network'],true) || !in_array($span,[16384,32768,65536],true))
			throw new \InvalidArgumentException('Unknown journey layout or landscape width.');

		$draft=['layout'=>$layout,'span'=>$span,'direction'=>self::direction($file['direction'] ?? 'eastbound')];
		if($layout==='network') {
			if(!is_string($file['plan'] ?? null)) throw new \InvalidArgumentException('Missing journey route text.');
			$network=new JourneyNetwork($file['plan']);
			$stage=$file['stage'] ?? $network->start;
			if(!is_string($stage) || !isset($network->nodes[$stage])) throw new \InvalidArgumentException('Unknown selected journey stage.');
			$draft+=['plan'=>$network->plan,'nodes'=>$network->nodes,'stage'=>$stage];
			$ids=$network->order;
		} else {
			$ids=['W',...JourneyClimate::exits($layout==='divide' ? 2 : 1)];
			$squares=$file['squares'] ?? null;
			if(!is_array($squares) || !array_is_list($squares) || count($squares)!==count($ids))
				throw new \InvalidArgumentException('The landscape count does not match the journey layout.');
			foreach($squares as $square) {
				if(!is_array($square) || !in_array($square['preset'] ?? null,Recipe::PRESETS,true)
					|| (array_key_exists('flipNorthSouth',$square) && !is_bool($square['flipNorthSouth'])))
					throw new \InvalidArgumentException('Invalid journey landscape or orientation.');
				$draft['squares'][]=['preset'=>$square['preset'],'seed'=>JourneyRoad::seedOverride($square['seed'] ?? null) ?? '',
					'flipNorthSouth'=>$square['flipNorthSouth'] ?? false];
			}
		}
		$climate=$file['climate'] ?? null;
		if($climate!==null && !is_array($climate)) throw new \InvalidArgumentException('Invalid journey weather boundaries.');
		$draft['climate']=$climate===null ? null : (new JourneyClimate($climate,$ids))->plan();
		return $draft;
	}
}

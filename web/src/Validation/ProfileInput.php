<?php
declare(strict_types=1);
final class ProfileInput
{
    public static function displayName(mixed $value):string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen(trim($value))<1||mb_strlen(trim($value))>100||preg_match('/[\x00-\x1F\x7F]/u',$value))
            throw new ApiError(422,'validation_failed','Check the supplied fields.',['display_name'=>'Use 1–100 characters without control characters.']);
        return trim($value);
    }
    public static function patch(array $body):array
    {
        RecordInput::fields($body,['display_name','age']);
        if($body===[])RecordInput::fail('body','Supply display_name and/or age.');
        $input=[];$errors=[];
        foreach(['display_name','age'] as $field)if(array_key_exists($field,$body)){
            try{$input[$field]=$field==='age'?self::age($body[$field]):self::displayName($body[$field]);}
            catch(ApiError $e){$errors+=$e->fields;}
        }
        if($errors)throw new ApiError(422,'validation_failed','Check the supplied fields.',$errors);
        return $input;
    }
    public static function age(mixed $value):?int
    {
        if($value===null)return null;
        if(!is_int($value)||$value<0||$value>130)
            throw new ApiError(422,'validation_failed','Check the supplied fields.',['age'=>'Use a whole-number age from 0 to 130, or null to leave it blank.']);
        return $value;
    }
}

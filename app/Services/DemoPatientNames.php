<?php

namespace App\Services;

class DemoPatientNames
{
    public static function firstNameForSequence(int $number, string $sex): string
    {
        $givenNames = $sex === 'Female'
            ? ['Maricel', 'Camille', 'Rosalinda', 'Janelle', 'Kristine', 'Lucia', 'Angela', 'Bianca',
                'Catherine', 'Diana', 'Elena', 'Fatima', 'Gabriela', 'Hannah', 'Isabel', 'Joanna',
                'Katrina', 'Lorena', 'Michelle', 'Nicole', 'Patricia', 'Queenie', 'Regina', 'Sabrina',
                'Teresa', 'Vanessa', 'Wendy', 'Yasmin', 'Zara', 'Alyssa', 'Beatriz', 'Celine']
            : ['Rafael', 'Paolo', 'Ernesto', 'Joshua', 'Adrian', 'Gabriel', 'Angelo', 'Benjamin',
                'Christian', 'Daniel', 'Emmanuel', 'Francis', 'Gregory', 'Henry', 'Isaac', 'Jerome',
                'Kenneth', 'Leonardo', 'Manuel', 'Nathaniel', 'Oliver', 'Patrick', 'Ricardo', 'Samuel',
                'Timothy', 'Vincent', 'William', 'Xavier', 'Zachary', 'Albert', 'Bernardo', 'Dominic'];
        $secondNames = $sex === 'Female'
            ? ['Mae', 'Rose', 'Grace', 'Joy', 'Anne', 'Marie', 'Faith', 'Hope',
                'Claire', 'Jane', 'Louise', 'Pearl', 'Sofia', 'Victoria', 'Andrea', 'Celeste',
                'Denise', 'Estelle', 'Faye', 'Giselle', 'Hazel', 'Irene', 'Jade', 'Kate',
                'Lily', 'Monique', 'Noelle', 'Olivia', 'Paige', 'Ruth', 'Simone', 'Therese']
            : ['Miguel', 'Luis', 'Carlo', 'Andre', 'Jose', 'Juan', 'Marco', 'Anton',
                'Lorenzo', 'Mateo', 'Enrique', 'Joaquin', 'Sebastian', 'Tomas', 'Andres', 'Diego',
                'Eduardo', 'Felipe', 'Gustavo', 'Hector', 'Ivan', 'Julian', 'Kevin', 'Lance',
                'Martin', 'Noel', 'Oscar', 'Philip', 'Ramon', 'Sergio', 'Victor', 'Warren'];
        $index = max(0, $number - 1);
        $givenNameIndex = $index % count($givenNames);
        $secondNameIndex = ($givenNameIndex + intdiv($index, count($givenNames))) % count($secondNames);

        return $givenNames[$givenNameIndex].' '.$secondNames[$secondNameIndex];
    }

    /** @return array{middle_name: string, last_name: string} */
    public static function forSequence(int $number): array
    {
        $surnames = [
            'Dela Cruz', 'Bautista', 'Navarro', 'Ramos', 'Villanueva', 'Santos', 'Garcia', 'Mendoza',
            'Torres', 'Reyes', 'Aquino', 'Flores', 'Castillo', 'Rivera', 'Gonzales', 'Cruz',
            'Fernandez', 'Lopez', 'Perez', 'Santiago', 'Soriano', 'Mercado', 'Aguilar', 'Morales',
            'Domingo', 'Valdez', 'Pascual', 'Salazar', 'Jimenez', 'Castro', 'Medina', 'Roxas',
        ];
        $index = max(0, $number - 1);
        $lastNameIndex = $index % count($surnames);
        $middleNameOffset = 1 + intdiv($index, count($surnames)) % (count($surnames) - 1);

        return [
            'middle_name' => $surnames[($lastNameIndex + $middleNameOffset) % count($surnames)],
            'last_name' => $surnames[$lastNameIndex],
        ];
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Enums\GroupRole;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterUserRequest;
use App\Http\Resources\HotelResource;
use App\Http\Resources\UserResource;
use App\Models\Hotel;
use App\Models\User;
use App\Notifications\WelcomeNotification;
use App\Services\Settings\SettingsWriter;
use App\Support\Audit\EventLogger;
use App\Support\Settings\SettingsSection;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RegisterUserController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', 'min:8'],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        event(new Registered($user));
        Auth::login($user);

        return redirect('/');
    }

    public function apiStore(RegisterUserRequest $request, SettingsWriter $settings)
    {
        $validated = $request->validated();

        // One entry for the whole registration: the user has no hotel, and
        // nobody is signed in, while the records are being created.
        [$user, $hotel] = EventLogger::withoutRecording(fn () => DB::transaction(function () use ($validated, $settings) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => UserRole::ADMIN,
            ]);

            $hotel = new Hotel([
                'name' => $validated['hotel']['name'],
                'slug' => Str::slug($validated['hotel']['name']),
                'city' => $validated['hotel']['city'],
                'country_code' => $validated['hotel']['country_code'] ?? null,
                'address' => $validated['hotel']['address'] ?? null,
                'timezone' => $validated['hotel']['timezone'] ?? 'UTC',
                'currency' => $validated['hotel']['currency'] ?? 'USD',
                'email' => $validated['hotel']['email'] ?? null,
                'phone' => $validated['hotel']['phone'] ?? null,
                'whatsapp_number' => $validated['hotel']['whatsapp_number'] ?? null,
            ]);
            // Before the save: the hotel's default teams are made as it is created.
            $settings->start($hotel, SettingsSection::GENERAL, ['language' => $validated['hotel']['language'] ?? null]);
            $hotel->save();

            // The hotel's creating hook made its account, so this customer is
            // the owner of an account nobody else can already own.
            $user->update([
                'hotel_id' => $hotel->id,
                'hotel_group_id' => $hotel->hotel_group_id,
                'group_role' => GroupRole::OWNER,
            ]);

            return [$user, $hotel];
        }));

        EventLogger::actingAs($user, fn () => EventLogger::record($hotel, 'registered'));

        event(new Registered($user));

        $user->notify(new WelcomeNotification($hotel->name));

        return apiResponse(__('User registered successfully.'), 201, [
            // staffRole makes the resource include `permissions`, the same as
            // the login response.
            'user' => UserResource::make($user->load('staffRole')),
            'hotel' => HotelResource::make($hotel->load('setup')),
        ]);
    }
}
